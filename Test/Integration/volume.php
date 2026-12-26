<?php
declare(strict_types=1);

use KramKit\RequestQuote\Model\Admin\SalesOffer;
use KramKit\RequestQuote\Model\Basket\Import;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Query;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Model\StockByWebsiteIdResolverInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\User\Model\User;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
if ($argc !== 6 || getenv('RFQ_VOLUME_TEST') !== '1' || !getenv('RFQ_TEST_DB')
    || !preg_match('/^[1-9][0-9]{0,4}$/D', $argv[2]) || (int)$argv[2] > 65535
    || !filter_var($argv[3], FILTER_VALIDATE_EMAIL) || !str_ends_with($argv[3], '@example.test')
    || !preg_match('/^[a-z0-9_.-]+$/iD', $argv[4])
) {
    fwrite(STDERR, "Set RFQ_VOLUME_TEST=1 and RFQ_TEST_DB, then pass MAGENTO_ROOT STORE_ID BUYER_EMAIL SELLER_USERNAME FILE.\n");
    exit(1);
}
$maximumMs = getenv('RFQ_MAX_PUBLISH_P95_MS');
if ($maximumMs !== false && !preg_match('/^[1-9][0-9]{0,5}$/D', $maximumMs)) {
    fwrite(STDERR, "RFQ_MAX_PUBLISH_P95_MS must be a positive integer up to 999999.\n");
    exit(1);
}
$root = realpath($argv[1]);
if ($root === false || !is_file($root . '/app/bootstrap.php') || !is_file($argv[5]) || !is_readable($argv[5])) {
    throw new RuntimeException('Use an installed Magento root and a readable 100-row fixture file.');
}
// Each nonempty row uses SKU, quantity and unit price, using the native sales offer CSV or TSV format.
$lines = file_get_contents($argv[5], length: 131073);
if ($lines === false || $lines === '' || strlen($lines) > 131072) {
    throw new RuntimeException('The fixture must contain 100 product rows within the native import size limit.');
}

require $root . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$om->configure($om->get(ConfigLoaderInterface::class)->load('adminhtml'));
$requests = $om->get(Requests::class);
$resource = $om->get(ResourceConnection::class);
$db = $requests->connection();
$storeId = (int)$argv[2];
if ($db->fetchOne('SELECT DATABASE()') !== getenv('RFQ_TEST_DB') || $db->getTransactionLevel() !== 0
    || $db !== $resource->getConnection('checkout') || $db !== $resource->getConnection('sales')
    || !$om->get(Config::class)->salesEnabled($storeId)
) {
    throw new RuntimeException('Select the disposable database on a shared connection and enable sales offers for the store.');
}
$seller = $om->create(User::class)->loadByUsername($argv[4]);
if (!$seller->getId() || !$seller->getIsActive() || !str_ends_with((string)$seller->getEmail(), '@example.test')) {
    throw new RuntimeException('Use an active administrator with an example.test email address.');
}
$stores = $om->get(StoreManagerInterface::class);
if (!$stores->getStore($storeId)->isActive()) {
    throw new RuntimeException('Use an active disposable store view.');
}
$stores->setCurrentStore(0);
$om->get(Session::class)->setUser($seller);
$sales = $om->get(SalesOffer::class);
$query = $om->get(Query::class);
$fields = [
    'email' => $argv[3],
    'store_id' => $argv[2],
    'days' => '7',
    'lines' => $lines,
    'message' => 'Volume acceptance fixture',
];

$expected = [];
$subtotal = '0.0000';
foreach ($om->get(Import::class)->parse($lines, true) as $line) {
    $sku = strtolower($line['sku']);
    $unitPrice = $line['target_price'];
    $rowTotal = bcadd(bcmul($line['qty'], $unitPrice, 8), '0.00005', 4);
    $expected[$sku] = ['qty' => $line['qty'], 'unit_price' => $unitPrice, 'row_total' => $rowTotal];
    $subtotal = bcadd($subtotal, $rowTotal, 4);
}
if (count($expected) !== 100) {
    throw new RuntimeException('Supply exactly 100 distinct simple SKUs using three columns per row.');
}
$tables = array_map($requests->table(...), [
    'kramkit_rfq', 'kramkit_rfq_item', 'kramkit_rfq_event', 'kramkit_rfq_handoff',
]);
foreach ($tables as $table) {
    if (strtoupper((string)$db->fetchOne(
        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        [$table]
    )) !== 'INNODB') {
        throw new RuntimeException('Rollback requires all sales offer tables to use InnoDB.');
    }
}
$count = static fn (string $table, string $column, int|string $value): int => (int)$db->fetchOne(
    $db->select()->from($table, 'COUNT(*)')->where("$column = ?", $value)
);
$assertRolledBack = static function (string $token, int $id) use ($count, $tables): void {
    if ($count($tables[0], 'submission_key', $token) !== 0) {
        throw new RuntimeException('Sales offer header survived rollback.');
    }
    foreach ($tables as $table) {
        if ($id && $count($table, 'request_id', $id) !== 0) {
            throw new RuntimeException('Sales offer records survived rollback.');
        }
    }
};
$assertItems = static function (array $items, ?array $amounts = null) use ($expected): void {
    if (count($items) !== 100 || ($amounts !== null && count($amounts) !== 100)
        || count(array_unique(array_column($items, 'product_id'))) !== 100
    ) {
        throw new RuntimeException('Expected 100 lines and 100 distinct products.');
    }
    if (array_map('strtolower', array_column($items, 'sku')) !== array_map('strval', array_keys($expected))) {
        throw new RuntimeException('The order of the submitted SKUs changed.');
    }
    $remaining = $expected;
    foreach ($items as $index => $item) {
        $sku = strtolower($item['sku']);
        $expectedLine = $remaining[$sku] ?? null;
        $priced = $amounts === null ? $item : $amounts[$index + 1];
        if ($expectedLine === null || $item['qty'] !== $expectedLine['qty']
            || $priced['unit_price'] !== $expectedLine['unit_price'] || $priced['row_total'] !== $expectedLine['row_total']
            || $item['target_price'] !== null
        ) {
            throw new RuntimeException('A preview or persisted line lost its SKU, quantity or expected amounts.');
        }
        unset($remaining[$sku]);
    }
};

$profiler = $db->getProfiler();
$measure = static function (Closure $operation) use ($profiler): array {
    $wasEnabled = $profiler->getEnabled();
    $profiler->setEnabled(true);
    $profiler->clear();
    try {
        $start = hrtime(true);
        $result = $operation();
        $milliseconds = (hrtime(true) - $start) / 1e6;
        $sql = $profiler->getTotalNumQueries();
        if ($sql < 1) {
            throw new RuntimeException('The Magento adapter profiler did not capture a SQL query.');
        }
        $writes = $profiler->getTotalNumQueries(
            Zend_Db_Profiler::INSERT | Zend_Db_Profiler::UPDATE | Zend_Db_Profiler::DELETE
        );
        return [$result, $milliseconds, $sql, $writes];
    } finally {
        $profiler->setEnabled($wasEnabled);
        $profiler->clear();
    }
};

if (getenv('RFQ_TEST_RESERVATION') === '1') {
    $table = $requests->table('inventory_reservation');
    $engine = $db->fetchOne(
        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        [$table]
    );
    if (strtoupper((string)$engine) !== 'INNODB') {
        throw new RuntimeException('Use transactional Inventory reservations for the stock change test.');
    }
    $websiteId = (int)$stores->getStore($storeId)->getWebsiteId();
    $stockId = (int)$om->get(StockByWebsiteIdResolverInterface::class)->execute($websiteId)->getStockId();
    $token = bin2hex(random_bytes(16));
    $db->beginTransaction();
    try {
        $preview = $sales->preview($fields);
        $lastItem = $preview['items'][array_key_last($preview['items'])];
        $sku = $lastItem['sku'];
        $available = $om->get(GetProductSalableQtyInterface::class)->execute($sku, $stockId);
        if ($available <= 0) {
            throw new RuntimeException('Use a stocked final SKU with stock management and no backorders.');
        }
        // Only the disposable transaction should see the reservation. Never dispatch an inventory event.
        $db->insert($table, [
            'stock_id' => $stockId, 'sku' => $sku, 'quantity' => -$available, 'metadata' => '{}',
        ]);
        $reservation = (int)$db->lastInsertId($table);
        try {
            $sales->publish($fields, $preview, $token);
            throw new RuntimeException('Publication reused stock from the preview.');
        } catch (LocalizedException $error) {
            if ($error->getRawMessage() !== 'The quoted quantity for item %1 is unavailable.'
                || $count($tables[0], 'submission_key', $token) !== 0
            ) {
                throw $error;
            }
        }
    } finally {
        $db->rollBack();
        $assertRolledBack($token, 0);
    }
    if ($count($table, 'reservation_id', $reservation)) {
        throw new RuntimeException('The test reservation survived rollback.');
    }
    echo "PASS  A new reservation blocked publication after preview and rolled back.\n";
}

$rejected = false;
$staleToken = bin2hex(random_bytes(16));
$db->beginTransaction();
try {
    $stalePreview = $sales->preview($fields);
    $stalePreview['offer']['items'][100]['unit_price'] = '0.0000';
    try {
        $sales->publish($fields, $stalePreview, $staleToken);
    } catch (LocalizedException $error) {
        if ($error->getRawMessage() !== 'The recipient or products changed. Review the offer again.') {
            throw $error;
        }
        $rejected = true;
    }
    if (!$rejected || $count($tables[0], 'submission_key', $staleToken) !== 0) {
        throw new RuntimeException('Publishing accepted or wrote an offer from a stale 100-line preview.');
    }
} finally {
    $db->rollBack();
    $assertRolledBack($staleToken, 0);
}

$previewTiming = $publishTiming = $previewQueries = $publishQueries = [];
$sampleCount = 20;
for ($sample = 0; $sample <= $sampleCount; ++$sample) {
    $token = bin2hex(random_bytes(16));
    $id = 0;
    $db->beginTransaction();
    try {
        [$preview, $previewMs, $previewSql, $previewWrites] = $measure(static fn (): array => $sales->preview($fields));
        if ($previewWrites !== 0 || $preview['offer']['subtotal'] !== $subtotal
            || $preview['store_id'] !== $storeId || (int)$stores->getStore()->getId() !== 0
        ) {
            throw new RuntimeException('The preview wrote a request or lost its subtotal or store scope.');
        }
        $assertItems($preview['items'], $preview['offer']['items']);
        if ($sample === 0) {
            $simpleCount = $db->fetchOne($db->select()
                ->from($requests->table('catalog_product_entity'), 'COUNT(*)')
                ->where('entity_id IN (?)', array_column($preview['items'], 'product_id'))
                ->where('type_id = ?', 'simple'));
            if ((int)$simpleCount !== 100) {
                throw new RuntimeException('The fixture must resolve to 100 distinct simple products.');
            }
        }

        [$id, $publishMs, $publishSql] = $measure(static fn (): int => $sales->publish($fields, $preview, $token));
        if (($sample === 0 && $sales->publish($fields, $preview, $token) !== $id)
            || $count($tables[0], 'submission_key', $token) !== 1 || (int)$stores->getStore()->getId() !== 0
        ) {
            throw new RuntimeException('Publishing or replay changed the number of requests or the store scope.');
        }
        $request = $query->getForAdmin($id);
        $event = $request['history'][0] ?? [];
        if ($request['origin'] !== 'sales' || $request['status'] !== 'offered' || (int)$request['version'] !== 1
            || (int)$request['owner_id'] !== (int)$seller->getId() || $request['order_id'] !== null
            || $request['subtotal'] !== $subtotal || count($request['history']) !== 1 || ($event['action'] ?? '') !== 'offer'
            || $event['actor_type'] !== 'seller' || (int)$event['actor_id'] !== (int)$seller->getId()
            || $event['message'] !== $fields['message'] || $event['subtotal'] !== $subtotal || count($event['prices']) !== 100
        ) {
            throw new RuntimeException('The published request, handoff or seller event did not match the reviewed offer.');
        }
        $assertItems($request['items']);
        if ($sample > 0) {
            $previewTiming[] = $previewMs;
            $publishTiming[] = $publishMs;
            $previewQueries[] = $previewSql;
            $publishQueries[] = $publishSql;
        }
    } finally {
        $db->rollBack();
        $assertRolledBack($token, $id);
    }
}

$report = static function (string $operation, array $timings, array $sql): float {
    sort($timings, SORT_NUMERIC);
    sort($sql, SORT_NUMERIC);
    $middle = intdiv(count($timings), 2);
    $p95 = (int)ceil(count($timings) * 0.95) - 1;
    printf("%s (%d warm samples)  p50 %.2f ms  p95 %.2f ms  SQL p50 %d  p95 %d  range %d–%d\n",
        $operation, count($timings), ($timings[$middle - 1] + $timings[$middle]) / 2, $timings[$p95], $sql[$middle - 1], $sql[$p95], $sql[0], end($sql));
    return $timings[$p95];
};
$report('Preview', $previewTiming, $previewQueries);
$publishP95 = $report('Publish', $publishTiming, $publishQueries);
if ($maximumMs !== false && $publishP95 > (int)$maximumMs) {
    fwrite(STDERR, "FAIL  Publication p95 exceeded the configured $maximumMs ms limit.\n");
    exit(1);
}
echo "PASS  Reviewed 100 distinct simple SKUs, rejected a stale preview, verified persistence and replay, and rolled back every offer.\n";
