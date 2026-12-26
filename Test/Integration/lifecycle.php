<?php
declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(2);
}
if (getenv('RFQ_LIFECYCLE_CHECK') !== '1' || !in_array($argc, [3, 5], true)) {
    fwrite(STDERR, "Set RFQ_LIFECYCLE_CHECK=1 and pass MAGENTO_ROOT all|STORE_ID [FROM_ID TO_ID].\n");
    exit(2);
}
$positiveId = static fn (string $value, int $max): int|false => filter_var(
    $value,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1, 'max_range' => $max]]
);
$root = realpath($argv[1]);
$store = $argv[2] === 'all' ? null : $positiveId($argv[2], 65535);
$from = $argc === 5 ? $positiveId($argv[3], 4294967295) : 0;
$to = $argc === 5 ? $positiveId($argv[4], 4294967295) : 4294967295;
if ($root === false || !is_file($root . '/app/bootstrap.php') || $store === false || $from === false
    || $to === false || $from > $to
) {
    fwrite(STDERR, "Invalid Magento root, store ID or inclusive ID range.\n");
    exit(2);
}

ini_set('display_errors', '0');
$phase = 'Magento bootstrap';
try {
    require $root . '/app/bootstrap.php';
    $om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    $resource = $om->get(ResourceConnection::class);
    $db = $resource->getConnection();
    if ($db !== $resource->getConnection('checkout') || $db !== $resource->getConnection('sales')) {
        fwrite(STDERR, "The default, checkout and sales resources must share a database connection.\n");
        exit(2);
    }
    $phase = 'read-only database session';
    $version = (string)$db->fetchOne('SELECT VERSION()');
    $mariaDb = stripos($version, 'MariaDB') !== false;
    if (!$mariaDb && (int)$version < 8) {
        fwrite(STDERR, "Use a Magento-supported MySQL 8+ or MariaDB installation.\n");
        exit(2);
    }
    $bounded = static fn (string $select): string => $mariaDb
        ? 'SET STATEMENT max_statement_time=5 FOR SELECT ' . $select
        : 'SELECT /*+ MAX_EXECUTION_TIME(5000) */ ' . $select;

    $db->query('SET SESSION lock_wait_timeout = 5');
    $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    try {
        $phase = 'schema inventory';
        $schema = simplexml_load_file(__DIR__ . '/../../etc/db_schema.xml', options: LIBXML_NONET);
        if ($schema === false) {
            throw new RuntimeException('Schema declaration unavailable.');
        }

        $tables = [];
        foreach ($schema->table as $table) {
            $name = (string)$table['name'];
            $tables[$name] = $resource->getTableName($name, (string)$table['resource']);
        }
        foreach (['store', 'sales_order_payment'] as $name) {
            $tables[$name] = $resource->getTableName($name, $name === 'store' ? 'default' : 'sales');
        }
        $physicalNames = $db->quote(array_values($tables));
        $filters = "TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($physicalNames)";
        $engines = $db->fetchPairs($bounded("TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE $filters"));
        $columns = [];
        foreach ($db->fetchAll($bounded(
            'TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, '
            . "NUMERIC_PRECISION, NUMERIC_SCALE, IS_NULLABLE, EXTRA FROM information_schema.COLUMNS WHERE $filters"
        )) as $column) {
            $columns[$column['TABLE_NAME']][$column['COLUMN_NAME']] = $column;
        }
        $indexes = [];
        foreach ($db->fetchAll($bounded(
            'TABLE_NAME, INDEX_NAME, NON_UNIQUE, INDEX_TYPE, COLUMN_NAME, SUB_PART '
            . "FROM information_schema.STATISTICS WHERE $filters ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX"
        )) as $index) {
            $indexes[$index['TABLE_NAME']][$index['INDEX_NAME']][] = $index;
        }
        $foreignKeys = [];
        foreach ($db->fetchAll($bounded(
            'k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE '
            . 'FROM information_schema.KEY_COLUMN_USAGE k INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r '
            . 'ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.TABLE_NAME = k.TABLE_NAME '
            . 'AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME '
            . "WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME IN ($physicalNames) "
            . 'AND k.REFERENCED_TABLE_SCHEMA = DATABASE()'
        )) as $fk) {
            $foreignKeys[$fk['TABLE_NAME']][] = [
                $fk['COLUMN_NAME'], $fk['REFERENCED_TABLE_NAME'], $fk['REFERENCED_COLUMN_NAME'], $fk['DELETE_RULE'],
            ];
        }

        $schemaIssues = [];
        foreach ($tables as $name => $physicalName) {
            if (strtolower((string)($engines[$physicalName] ?? '')) !== 'innodb') {
                $schemaIssues[] = "$name is missing or is not InnoDB";
            }
        }
        foreach ($schema->table as $table) {
            $name = (string)$table['name'];
            $physicalName = $tables[$name];
            if (!isset($columns[$physicalName])) {
                continue;
            }
            foreach ($table->column as $column) {
                $columnName = (string)$column['name'];
                $actual = $columns[$physicalName][$columnName] ?? null;
                $type = (string)$column->attributes('xsi', true)['type'];
                $expectedType = $type === 'boolean' ? 'tinyint' : $type;
                if ($actual === null || $actual['DATA_TYPE'] !== $expectedType
                    || ($actual['IS_NULLABLE'] === 'YES') !== ((string)$column['nullable'] === 'true')
                    || str_contains($actual['EXTRA'], 'auto_increment') !== ((string)$column['identity'] === 'true')
                    || str_contains($actual['COLUMN_TYPE'], 'unsigned') !== ((string)$column['unsigned'] === 'true')
                    || (isset($column['length']) && (int)$actual['CHARACTER_MAXIMUM_LENGTH'] !== (int)$column['length'])
                    || (isset($column['precision']) && (int)$actual['NUMERIC_PRECISION'] !== (int)$column['precision'])
                    || (isset($column['scale']) && (int)$actual['NUMERIC_SCALE'] !== (int)$column['scale'])
                ) {
                    $schemaIssues[] = "$name.$columnName is missing or has an incompatible definition";
                }
            }

            foreach ($table->xpath('constraint | index') as $key) {
                $type = (string)$key->attributes('xsi', true)['type'];
                $reference = (string)$key['referenceId'];
                if ($type === 'foreign') {
                    $target = (string)$key['referenceTable'];
                    $expected = [
                        (string)$key['column'], $tables[$target] ?? $resource->getTableName($target),
                        (string)$key['referenceColumn'], (string)$key['onDelete'],
                    ];
                    $found = in_array($expected, $foreignKeys[$physicalName] ?? [], true);
                } else {
                    $expected = array_map(static fn (SimpleXMLElement $c): string => (string)$c['name'], $key->xpath('column'));
                    $found = false;
                    foreach ($indexes[$physicalName] ?? [] as $indexName => $parts) {
                        $indexType = (int)$parts[0]['NON_UNIQUE'] === 1 ? 'index'
                            : ($indexName === 'PRIMARY' ? 'primary' : 'unique');
                        if ($indexType === ($type ?: 'index')
                            && strcasecmp($parts[0]['INDEX_TYPE'], (string)($key['indexType'] ?? 'btree')) === 0
                            && array_column($parts, 'COLUMN_NAME') === $expected
                            && array_filter(array_column($parts, 'SUB_PART')) === []
                        ) {
                            $found = true;
                            break;
                        }
                    }
                }
                if (!$found) {
                    $schemaIssues[] = "$name is missing or has an incompatible key $reference";
                }
            }
        }
        $requiredCoreColumns = [
            'store' => ['store_id'],
            'quote' => ['entity_id', 'store_id', 'is_active'],
            'sales_order' => ['entity_id', 'store_id', 'increment_id', 'state'],
            'sales_order_payment' => ['parent_id', 'method'],
        ];
        foreach ($requiredCoreColumns as $name => $requiredColumns) {
            foreach ($requiredColumns as $column) {
                if (!isset($columns[$tables[$name]][$column])) {
                    $schemaIssues[] = "$name.$column is required by this check";
                }
            }
        }
        if ($schemaIssues) {
            foreach ($schemaIssues as $issue) {
                fwrite(STDERR, "SCHEMA  $issue\n");
            }
            $exitCode = 1;
        } else {
            $names = [];
            foreach ($tables as $name => $physicalName) {
                $names['{' . $name . '}'] = $db->quoteIdentifier($physicalName);
            }
            $fetch = static fn (string $select) => $db->fetchOne($bounded(strtr($select, $names)));
            if ($store !== null && !$fetch("1 FROM {store} WHERE store_id = $store")) {
                fwrite(STDERR, "The store view does not exist.\n");
                $exitCode = 2;
            } else {
                echo "SCHEMA  compatible\n";
                $exitCode = 0;
                $count = static function (string $label, string $description, string $query, string $key, string $scope) use (
                    $fetch,
                    $from,
                    $to,
                    $store,
                    &$exitCode,
                    &$phase
                ): void {
                    $phase = "the record check for $description";
                    $scopeFilter = $store === null ? '' : " AND $scope = $store";
                    $rangeFilter = " AND $key BETWEEN $from AND $to";
                    $value = $fetch("COUNT(*) FROM (SELECT 1 FROM $query$scopeFilter$rangeFilter LIMIT 1001) hits");
                    if ($value === false) {
                        throw new RuntimeException('Record count unavailable.');
                    }
                    $result = (int)$value;
                    $display = $result > 1000 ? '1000+' : (string)$result;
                    if ($result && $label === 'ISSUE') {
                        $exitCode = 1;
                    }
                    echo "$label  $display  $description\n";
                };
                checkRfqLifecycleRecords($count);
            }
        }
    } finally {
        $db->query('ROLLBACK');
    }
    exit($exitCode);
} catch (Throwable) {
    fwrite(STDERR, "The lifecycle check could not finish during $phase.\n");
    exit(2);
}

function checkRfqLifecycleRecords(Closure $count): void
{
    $event = '{kramkit_rfq_event}';
    $request = '{kramkit_rfq}';
    $order = '{sales_order}';
    $payment = '{kramkit_rfq_payment}';
    $hosted = "('pending', 'checking', 'open', 'review')";

    $count('ISSUE', 'requests missing the current revision',
        "$request r LEFT JOIN $event e ON e.request_id = r.request_id AND e.version = r.version "
        . 'WHERE (r.version = 0 OR e.request_id IS NULL)', 'r.request_id', 'r.store_id');
    $count('ISSUE', 'revision gaps, revisions ahead of their request, or events without a request',
        "$event e LEFT JOIN $request r ON r.request_id = e.request_id "
        . "LEFT JOIN $event prev ON prev.request_id = e.request_id AND prev.version = CAST(e.version AS SIGNED) - 1 "
        . 'WHERE (r.request_id IS NULL OR e.version = 0 OR e.version > r.version '
        . 'OR (e.version > 1 AND prev.request_id IS NULL))', 'e.request_id', 'r.store_id');
    foreach ([
        '{kramkit_rfq_draft}' => 'request_version',
        '{kramkit_rfq_approval}' => 'request_version',
        '{kramkit_rfq_margin_exception}' => 'version',
        '{kramkit_rfq_reminder}' => 'version',
    ] as $table => $revision) {
        $count('ISSUE', trim($table, '{}') . ' rows without a matching revision',
            "$table related LEFT JOIN $request r ON r.request_id = related.request_id "
            . "LEFT JOIN $event e ON e.request_id = related.request_id AND e.version = related.$revision "
            . 'WHERE (r.request_id IS NULL OR e.request_id IS NULL)', 'related.request_id', 'r.store_id');
    }
    $count('ISSUE', 'pending notifications without a schedule',
        "$event e LEFT JOIN $request r ON r.request_id = e.request_id "
        . "WHERE e.notify_status = 'pending' AND e.notify_at IS NULL", 'e.request_id', 'r.store_id');
    $count('ISSUE', 'pending reminders without a schedule',
        '{kramkit_rfq_reminder} rem LEFT JOIN ' . $request . ' r ON r.request_id = rem.request_id '
        . "WHERE rem.status = 'pending' AND rem.next_at IS NULL", 'rem.request_id', 'r.store_id');

    $count('ISSUE', 'ordered requests with an incomplete order or accepted-revision link',
        "$request r LEFT JOIN $order o ON o.entity_id = r.order_id "
        . "LEFT JOIN $event e ON e.request_id = r.request_id AND e.version = r.order_version AND e.action = 'accept' "
        . "LEFT JOIN $event placed ON placed.request_id = r.request_id AND placed.version = r.version AND placed.action = 'order' "
        . "WHERE (r.status = 'ordered' OR r.order_id IS NOT NULL OR r.order_version IS NOT NULL "
        . 'OR r.order_increment_id IS NOT NULL OR r.order_token_hash IS NOT NULL) '
        . "AND (r.status <> 'ordered' OR o.entity_id IS NULL OR e.request_id IS NULL OR placed.request_id IS NULL "
        . 'OR r.version <> r.order_version + 1 OR r.order_token_hash IS NULL '
        . 'OR NOT (o.kramkit_rfq_id <=> r.request_id AND o.kramkit_rfq_version <=> r.order_version '
        . 'AND o.store_id <=> r.store_id AND o.increment_id <=> r.order_increment_id))', 'r.request_id', 'r.store_id');
    $count('ISSUE', 'orders with incomplete quote provenance or a mismatched surviving request',
        "$order o LEFT JOIN $request r ON r.request_id = o.kramkit_rfq_id "
        . 'WHERE (o.kramkit_rfq_id IS NOT NULL OR o.kramkit_rfq_version IS NOT NULL) '
        . 'AND (COALESCE(o.kramkit_rfq_id, 0) = 0 OR COALESCE(o.kramkit_rfq_version, 0) = 0 '
        . 'OR (r.request_id IS NOT NULL AND NOT (o.entity_id <=> r.order_id AND o.store_id <=> r.store_id '
        . 'AND o.kramkit_rfq_version <=> r.order_version)))', 'o.entity_id', 'o.store_id');

    $count('ISSUE', 'hosted payment records without a consistent order or payment method',
        "$payment p LEFT JOIN $order o ON o.entity_id = p.order_id "
        . "LEFT JOIN $request r ON r.request_id = o.kramkit_rfq_id "
        . 'WHERE (o.entity_id IS NULL OR COALESCE(o.kramkit_rfq_id, 0) = 0 '
        . 'OR COALESCE(o.kramkit_rfq_version, 0) = 0 '
        . "OR (NOT (o.store_id <=> p.store_id) AND (o.store_id IS NOT NULL OR p.status IN $hosted)) "
        . 'OR (r.request_id IS NOT NULL AND NOT (r.order_id <=> p.order_id AND r.store_id <=> p.store_id '
        . 'AND r.order_version <=> o.kramkit_rfq_version)) '
        . 'OR NOT EXISTS (SELECT 1 FROM {sales_order_payment} method WHERE method.parent_id = p.order_id '
        . "AND method.method = 'kramkit_rfq_stripe') "
        . "OR (p.status IN $hosted AND o.state <> 'pending_payment') "
        . "OR p.status NOT IN ('pending', 'checking', 'open', 'review', 'paid', 'expired'))",
        'p.order_id', 'p.store_id');
    $count('ISSUE', 'hosted RFQ orders without a local payment record',
        "$order o LEFT JOIN $payment p ON p.order_id = o.entity_id "
        . 'WHERE p.order_id IS NULL '
        . 'AND EXISTS (SELECT 1 FROM {sales_order_payment} method WHERE method.parent_id = o.entity_id '
        . "AND method.method = 'kramkit_rfq_stripe')", 'o.entity_id', 'o.store_id');
    $count('ISSUE', 'RFQ checkout carts marked active',
        '{quote} q WHERE q.kramkit_rfq_id IS NOT NULL AND q.is_active <> 0', 'q.entity_id', 'q.store_id');

    $count('RETAIN', 'order references without a surviving request',
        "$order o LEFT JOIN $request r ON r.request_id = o.kramkit_rfq_id "
        . 'WHERE o.kramkit_rfq_id IS NOT NULL AND r.request_id IS NULL', 'o.entity_id', 'o.store_id');
    $count('RETAIN', 'unsettled hosted payments', "$payment p WHERE p.status IN $hosted", 'p.order_id', 'p.store_id');
    $count('RETAIN', 'requests in negotiation or awaiting checkout',
        "$request r WHERE r.status IN ('submitted', 'offered', 'countered', 'accepted')", 'r.request_id', 'r.store_id');
    $count('RETAIN', 'notifications awaiting evaluation',
        "$event e INNER JOIN $request r ON r.request_id = e.request_id WHERE e.notify_status = 'pending'",
        'e.request_id', 'r.store_id');
    $count('RETAIN', 'current-revision reminders pending or sending',
        "{kramkit_rfq_reminder} rem INNER JOIN $request r ON r.request_id = rem.request_id AND r.version = rem.version "
        . "WHERE rem.status IN ('pending', 'sending')", 'rem.request_id', 'r.store_id');
    $count('RETAIN', 'pending approvals for current requests and drafts',
        "{kramkit_rfq_approval} a INNER JOIN $request r ON r.request_id = a.request_id AND r.version = a.request_version "
        . 'INNER JOIN {kramkit_rfq_draft} d ON d.request_id = a.request_id AND d.request_version = a.request_version '
        . "AND d.revision = a.draft_revision WHERE a.decision = 'pending'", 'a.request_id', 'r.store_id');
}
