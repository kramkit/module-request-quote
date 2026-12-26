<?php
declare(strict_types=1);

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Reminder\Settings;
use KramKit\RequestQuote\Model\Reporting\Performance;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;

// Example: RFQ_TIMING_TEST=1 RFQ_TEST_DB=disposable php report-timing.php /path/to/magento 1
if (PHP_SAPI !== 'cli' || $argc !== 3 || getenv('RFQ_TIMING_TEST') !== '1'
    || !getenv('RFQ_TEST_DB') || !ctype_digit($argv[2]) || (int)$argv[2] < 1) {
    fwrite(STDERR, "Use an isolated Magento install: set RFQ_TIMING_TEST=1 and RFQ_TEST_DB, then supply its root and enabled store ID.\n");
    exit(1);
}
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$storeId = (int)$argv[2];
$requests = $om->get(Requests::class);
$db = $requests->connection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('RFQ_TEST_DB') || !$om->get(Config::class)->isEnabled($storeId)) {
    throw new RuntimeException('The test database or enabled store does not match.');
}
if ($db->getTransactionLevel() !== 0) {
    throw new RuntimeException('The timing check requires its own transaction.');
}
$customerTable = $requests->table('customer_entity');
$requestTable = $requests->table('kramkit_rfq');
$eventTable = $requests->table('kramkit_rfq_event');
foreach ([$customerTable, $requestTable, $eventTable] as $table) {
    $engine = $db->fetchOne(
        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        [$table]
    );
    if (strtoupper((string)$engine) !== 'INNODB') {
        throw new RuntimeException('Rollback requires InnoDB for ' . $table);
    }
}
$stores = $om->get(StoreManagerInterface::class);
$websiteId = (int)$stores->getStore($storeId)->getWebsiteId();
$existingCurrencies = $db->fetchCol($db->select()->distinct()->from($requestTable, 'currency')
    ->where('store_id = ?', $storeId));
$currency = array_values(array_diff(['EUR', 'CHF', 'CAD', 'NZD', 'SEK', 'NOK', 'DKK'], $existingCurrencies))[0]
    ?? throw new RuntimeException('Use a test store with an unused fixture currency.');
$access = new class extends Access {
    public function __construct() {}
    public function seller(bool $manage = false): int { return 1; }
};
$settings = new class ($storeId) extends Settings {
    public function __construct(private readonly int $storeId) {}
    public function hours(int $storeId, string $kind): int { return $storeId === $this->storeId ? 2 : 24; }
};
$report = new Performance($access, $requests, $settings, $stores);
$now = time();
$standard = $now - 3 * 86400;
$nonce = bin2hex(random_bytes(16));
$email = 'rfq-timing-' . $nonce . '@example.test';

$fixtures = [
    ['cart', 'declined', $standard, ['submit@0', 'offer@120', 'counter@130', 'offer@251', 'counter@255', 'decline@285']],
    ['cart', 'cancelled', $standard, ['submit@0', 'cancel@30']],
    ['cart', 'submitted', $standard, ['submit@0']],
    ['cart', 'submitted', $now - 900, ['submit@0']],
    ['cart', 'declined', $standard, ['submit@0', 'decline@180']],
    ['cart', 'cancelled', $standard, ['submit@0', 'offer@10', 'counter@20', 'cancel@30']],
    ['cart', 'countered', $standard, ['submit@0', 'offer@20', 'counter@30']],
    ['cart', 'countered', $now - 4500, ['submit@0', 'offer@60', 'counter@70']],
    ['cart', 'declined', $now - 8 * 86400, ['submit@0', 'decline@30']],
    ['cart', 'submitted', $now - 31 * 86400, ['submit@0']],
    ['sales', 'offered', $standard, ['offer@0']],
    ['sales', 'declined', $standard, ['offer@0', 'counter@10', 'decline@130']],
    ['sales', 'countered', $standard, ['offer@0', 'counter@10']],
];
$assertMetrics = static function (array $row, array $expected, string $description): void {
    foreach ($expected as $field => $value) {
        if (!array_key_exists($field, $row)) {
            throw new RuntimeException($description . ': missing ' . $field . '.');
        }
        $actual = $row[$field];
        if ($value === null ? $actual !== null : $actual === null || abs((float)$actual - $value) > 0.0001) {
            throw new RuntimeException(sprintf('%s: %s expected %s, got %s.', $description, $field,
                var_export($value, true), var_export($actual, true)));
        }
    }
    echo "PASS  $description\n";
};
$findRow = static function (array $result, string $origin) use ($currency, $storeId): array {
    foreach ($result['rows'] as $row) {
        if ((int)$row['store_id'] === $storeId && $row['currency'] === $currency && $row['origin'] === $origin) {
            return $row;
        }
    }
    throw new RuntimeException('The report omitted the ' . $origin . ' timing cohort.');
};

$customerId = 0;
$ids = [];
$db->beginTransaction();
try {
    $db->insert($customerTable, ['email' => $email, 'store_id' => $storeId, 'website_id' => $websiteId]);
    $customerId = (int)$db->lastInsertId($customerTable);
    foreach ($fixtures as $index => [$origin, $status, $created, $actions]) {
        $history = [];
        $expires = gmdate('Y-m-d H:i:s', $now + 86400);
        foreach ($actions as $position => $actionAt) {
            [$action, $minute] = explode('@', $actionAt);
            $seller = in_array($action, ['offer', 'decline'], true);
            $history[] = [
                'version' => $position + 1,
                'action' => $action,
                'actor_type' => $seller ? 'seller' : 'buyer',
                'actor_id' => $seller ? 1 : $customerId,
                'message' => '',
                'amounts' => '[]',
                'subtotal' => $action === 'offer' ? '100.0000' : null,
                'expires_at' => $action === 'offer' ? $expires : null,
                'created_at' => gmdate('Y-m-d H:i:s', $created + (int)$minute * 60),
            ];
        }
        $key = substr(hash('sha256', $nonce . ':' . $index), 0, 32);
        $db->insert($requestTable, [
            'store_id' => $storeId, 'customer_id' => $customerId, 'origin' => $origin,
            'submission_key' => $key, 'submission_hash' => hash('sha256', $key), 'currency' => $currency,
            'status' => $status, 'version' => count($history),
            'subtotal' => str_contains(implode(' ', $actions), 'offer@') ? '100.0000' : null,
            'expires_at' => $status === 'offered' ? $expires : null,
            'created_at' => gmdate('Y-m-d H:i:s', $created), 'updated_at' => end($history)['created_at'],
        ]);
        $id = (int)$db->lastInsertId($requestTable);
        $ids[] = $id;
        $db->insertMultiple($eventTable, array_map(static fn (array $event): array => ['request_id' => $id] + $event, $history));
    }

    $week = $report->report(7);
    $assertMetrics($findRow($week, 'cart'), [
        'requests' => 8, 'reply_hours' => 2, 'first_turns' => 8, 'replies' => 5, 'minutes' => 78,
        'first_on_time' => 4, 'first_waiting' => 2, 'first_overdue' => 1, 'first_cancelled' => 1,
        'counter_turns' => 5, 'counter_replies' => 2, 'counter_minutes' => 75.5, 'counter_on_time' => 1,
        'counter_waiting' => 2, 'counter_overdue' => 1, 'counter_cancelled' => 1, 'offered' => 4, 'revised' => 1,
    ], 'First and counteroffer replies distinguish exact deadlines, late replies, seller declines and buyer cancellations');
    $assertMetrics($findRow($week, 'sales'), [
        'requests' => 3, 'first_turns' => 0, 'replies' => 0, 'minutes' => null,
        'first_on_time' => 0, 'first_waiting' => 0, 'first_overdue' => 0,
        'counter_turns' => 2, 'counter_replies' => 1, 'counter_minutes' => 120,
        'counter_on_time' => 1, 'counter_waiting' => 1, 'counter_overdue' => 1, 'offered' => 3,
    ], 'Sales offers enter reply timing only when the buyer counters');
    $assertMetrics($findRow($report->report(30), 'cart'), [
        'requests' => 9, 'replies' => 6, 'minutes' => 70, 'first_on_time' => 5,
    ], 'The 30-day cohort includes a reply on an older request');
    $assertMetrics($findRow($report->report(90), 'cart'), [
        'requests' => 10, 'replies' => 6, 'first_waiting' => 3, 'first_overdue' => 2,
    ], 'The 90-day cohort additionally includes the oldest overdue request');
} finally {
    $db->rollBack();
    foreach ([$customerTable => ['entity_id', [$customerId]], $requestTable => ['request_id', $ids],
        $eventTable => ['request_id', $ids]] as $table => [$field, $values]) {
        if ($values && (int)$db->fetchOne($db->select()->from($table, 'COUNT(*)')->where("$field IN (?)", $values))) {
            throw new RuntimeException('Rollback did not remove timing fixtures from ' . $table);
        }
    }
    echo "PASS  Timing fixtures rolled back\n";
}
