<?php
declare(strict_types=1);

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Admin\Inbox;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Reminder\Settings;
use KramKit\RequestQuote\Model\Reporting\Performance;
use KramKit\RequestQuote\Model\Reporting\SummaryCache;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\App\State;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

// Example: RFQ_LOAD_TEST=1 RFQ_TEST_DB=disposable php inbox-load.php /path/to/magento 1
if (PHP_SAPI !== 'cli' || $argc !== 3 || getenv('RFQ_LOAD_TEST') !== '1'
    || !getenv('RFQ_TEST_DB') || !ctype_digit($argv[2]) || (int)$argv[2] < 1) {
    fwrite(STDERR, "Use an isolated Magento install: set RFQ_LOAD_TEST=1 and RFQ_TEST_DB, then supply its root and enabled store ID.\n");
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
    throw new RuntimeException('The load check requires its own transaction.');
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
$websiteId = (int)$db->fetchOne(
    $db->select()->from($requests->table('store'), 'website_id')->where('store_id = ?', $storeId)
);
if (!$websiteId) {
    throw new RuntimeException('The requested store view was not found.');
}
$check = static function (bool $condition, string $description): void {
    if (!$condition) {
        throw new RuntimeException($description);
    }
    echo "PASS  $description\n";
};
$now = time();
$settings = $om->get(Settings::class);
$stores = $om->get(StoreManagerInterface::class);
$access = new class extends Access {
    public function __construct() {}
    public function seller(bool $manage = false): int { return 1; }
};
$clock = new class ($now) extends DateTime {
    public function __construct(private int $now) {}
    public function gmtTimestamp($input = null) { return $input === null ? $this->now : parent::gmtTimestamp($input); }
};
$inbox = new Inbox($requests, $access, $settings, $stores, $clock);
$existingCurrencies = $db->fetchCol($db->select()->distinct()->from($requestTable, 'currency')
    ->where('store_id = ?', $storeId)->where('origin = ?', 'cart'));
$currency = array_values(array_diff(['EUR', 'CHF', 'CAD', 'NZD', 'SEK', 'NOK', 'DKK'], $existingCurrencies))[0]
    ?? throw new RuntimeException('Use a test store with an unused fixture currency.');
$nonce = bin2hex(random_bytes(16));
$email = 'rfq-load-' . $nonce . '@example.test';
$customerId = 0;
$firstId = 0;
$lastId = 0;
$db->beginTransaction();
try {
    $db->insert($customerTable, ['email' => $email, 'store_id' => $storeId, 'website_id' => $websiteId]);
    $customerId = (int)$db->lastInsertId($customerTable);
    $paths = [
        'submitted' => ['submit'],
        'countered' => ['submit', 'offer', 'counter'],
        'offered' => ['submit', 'offer'],
        'accepted' => ['submit', 'offer', 'counter', 'offer', 'accept'],
        'declined' => ['submit', 'decline'],
    ];
    $statuses = array_keys($paths);
    $started = microtime(true);
    for ($offset = 0; $offset < 100000; $offset += 500) {
        $rows = [];
        $keys = [];
        for ($i = $offset; $i < $offset + 500; $i++) {
            $key = substr(hash('sha256', $nonce . ':' . $i), 0, 32);
            $keys[$key] = $i;
            $status = $statuses[$i % count($statuses)];
            $updated = $now - (($i % 2160) + 1) * 3600;
            $rows[] = [
                'store_id' => $storeId, 'customer_id' => $customerId, 'origin' => 'cart',
                'submission_key' => $key, 'submission_hash' => hash('sha256', $key), 'currency' => $currency,
                'status' => $status, 'version' => count($paths[$status]),
                'subtotal' => in_array('offer', $paths[$status], true) ? '100.0000' : null,
                'expires_at' => $status === 'offered' ? gmdate('Y-m-d H:i:s', $now + (12 + $i % 72) * 3600) : null,
                'created_at' => gmdate('Y-m-d H:i:s', $updated - 1800 * (count($paths[$status]) - 1)),
                'updated_at' => gmdate('Y-m-d H:i:s', $updated),
            ];
        }
        $db->insertMultiple($requestTable, $rows);
        $inserted = $db->fetchAll($db->select()->from($requestTable, ['request_id', 'submission_key', 'created_at', 'updated_at'])
            ->where('customer_id = ?', $customerId)->where('submission_key IN (?)', array_keys($keys)));
        if (count($inserted) !== 500) {
            throw new RuntimeException('A fixture batch was not inserted completely.');
        }
        $events = [];
        foreach ($inserted as $row) {
            $id = (int)$row['request_id'];
            $firstId = $firstId ? min($firstId, $id) : $id;
            $lastId = max($lastId, $id);
            $index = $keys[$row['submission_key']];
            $path = $paths[$statuses[$index % count($statuses)]];
            foreach ($path as $position => $action) {
                $seller = in_array($action, ['offer', 'decline'], true);
                $events[] = [
                    'request_id' => $id,
                    'version' => $position + 1,
                    'action' => $action,
                    'actor_type' => $seller ? 'seller' : 'buyer',
                    'actor_id' => $seller ? 1 : $customerId,
                    'message' => 'Synthetic negotiation',
                    'amounts' => '[]',
                    'subtotal' => $action === 'offer' ? '100.0000' : null,
                    'created_at' => gmdate('Y-m-d H:i:s', strtotime($row['created_at'] . ' UTC') + 1800 * $position),
                ];
            }
        }
        foreach (array_chunk($events, 500) as $batch) {
            $db->insertMultiple($eventTable, $batch);
        }
    }
    printf("Seeded 100,000 requests and 260,000 events in %.2f s.\n", microtime(true) - $started);
    $check((int)$db->fetchOne($db->select()->from($requestTable, 'COUNT(*)')->where('customer_id = ?', $customerId)) === 100000,
        'All synthetic requests were inserted');
    $check((int)$db->fetchOne($db->select()->from($eventTable, 'COUNT(*)')->where('request_id >= ?', $firstId)
        ->where('request_id <= ?', $lastId)) === 260000, 'All synthetic history events were inserted');

    foreach (['all' => '', 'overdue' => Inbox::OVERDUE, 'expiring' => Inbox::EXPIRING] as $label => $queue) {
        $filters = $inbox->normalizeFilters(['store_id' => $storeId, 'queue' => $queue], [$storeId => 'Test store']);
        // Independent SQL includes any pre-existing fixtures in the same store.
        $expected = $db->select()->from($requestTable, ['request_id'])->where('store_id = ?', $storeId);
        if ($queue === Inbox::OVERDUE) {
            $expected->where('status IN (?)', ['submitted', 'countered'])
                ->where('updated_at <= ?', gmdate('Y-m-d H:i:s', $now - $settings->hours($storeId, 'sales') * 3600));
            $order = ['updated_at ASC', 'request_id ASC'];
        } elseif ($queue === Inbox::EXPIRING) {
            $expected->where('status = ?', 'offered')->where('expires_at > ?', gmdate('Y-m-d H:i:s', $now))
                ->where('expires_at <= ?', gmdate('Y-m-d H:i:s', $now + 48 * 3600));
            $order = ['expires_at ASC', 'request_id ASC'];
        } else {
            $order = ['updated_at DESC', 'request_id DESC'];
        }
        $count = (int)$db->fetchOne((clone $expected)->reset(\Magento\Framework\DB\Select::COLUMNS)
            ->columns(new \Zend_Db_Expr('COUNT(*)')));
        $expectedIds = array_map('intval', $db->fetchCol((clone $expected)->order($order)->limit(20)));
        $compatibility = $inbox->page(1, $filters);
        $check($compatibility['total'] === $count
            && array_map('intval', array_column($compatibility['rows'], 'request_id')) === $expectedIds,
            $label . ' numbered links retain their original order and counts');
        $first = $inbox->browse($filters);
        if ($count > 20) {
            $second = $inbox->browse($filters, $first['next_cursor']);
            $previous = $inbox->browse($filters, $second['previous_cursor']);
            $nextIds = array_map('intval', $db->fetchCol((clone $expected)->order($order)->limit(20, 20)));
            $check($first['previous_cursor'] === null && $first['next_cursor'] !== null
                && $second['previous_cursor'] !== null
                && array_map('intval', array_column($second['rows'], 'request_id')) === $nextIds
                && array_map('intval', array_column($previous['rows'], 'request_id')) === $expectedIds,
                $label . ' next and previous pages preserve order across timestamp ties');
        }
        $samples = [];
        for ($iteration = 0; $iteration < 10; $iteration++) {
            $start = hrtime(true);
            $result = $inbox->browse($filters);
            $samples[] = (hrtime(true) - $start) / 1e6;
            if (array_map('intval', array_column($result['rows'], 'request_id')) !== $expectedIds) {
                throw new RuntimeException($label . ' queue returned incorrect results.');
            }
        }
        sort($samples);
        printf("PASS  %s: total %d, warm p50 %.2f ms, p95 %.2f ms (10 samples)\n",
            $label, $count, ($samples[4] + $samples[5]) / 2, $samples[9]);
    }
    $report = new Performance($access, $requests, $settings, $stores);
    // Never put the transaction's uncommitted results under the real admin cache identifier.
    $cache = new class ($om->get(CacheInterface::class), $nonce) implements CacheInterface {
        public int $writes = 0;
        public ?string $key = null;

        public function __construct(private CacheInterface $backend, private string $prefix) {}
        public function getFrontend() { return $this->backend->getFrontend(); }
        public function load($identifier) { return $this->backend->load($this->prefix . $identifier); }
        public function save($data, $identifier, $tags = [], $lifeTime = null)
        {
            ++$this->writes;
            $this->key = $identifier;
            return $this->backend->save($data, $this->prefix . $identifier, [], $lifeTime);
        }
        public function remove($identifier) { return $this->backend->remove($this->prefix . $identifier); }
        public function clean($tags = []) { throw new LogicException('No cache flush in the load test.'); }
    };
    $config = $om->get(Config::class);
    $snapshots = new SummaryCache(
        $cache, $om->get(LockManagerInterface::class), $config, $om->get(LoggerInterface::class)
    );
    try {
        $start = hrtime(true);
        $summary = $report->report(90, $snapshots);
        printf("90-day report took %.2f ms.\n", (hrtime(true) - $start) / 1e6);
        if ($config->reportLifetime() >= 10) {
            $timings = [];
            for ($iteration = 0; $iteration < 10; $iteration++) {
                $start = hrtime(true);
                $warm = $report->report(90, $snapshots);
                $timings[] = (hrtime(true) - $start) / 1e6;
                if ($warm['rows'] !== $summary['rows'] || $cache->writes !== 1 || !empty($warm['busy'])) {
                    throw new RuntimeException('Expected a single summary calculation across warm reads.');
                }
            }
            sort($timings);
            printf("PASS  Warm report with live queues: p50 %.2f ms, p95 %.2f ms (10 samples)\n",
                ($timings[4] + $timings[5]) / 2, $timings[9]);
        }
        foreach (['waiting' => 'updated_at', 'expiring' => 'expires_at'] as $type => $field) {
            $live = $db->select()->from($requestTable, 'request_id');
            if ($type === 'waiting') {
                $live->where('status IN (?)', ['submitted', 'countered']);
            } else {
                $live->where('status = ?', 'offered')->where('expires_at > ?', gmdate('Y-m-d H:i:s'))
                    ->where('expires_at <= ?', gmdate('Y-m-d H:i:s', time() + 48 * 3600));
            }
            $ids = $db->fetchCol($live->order([$field . ' ASC', 'request_id ASC'])->limit(20));
            $check(array_map('intval', $ids) === array_map('intval', array_column($summary[$type], 'request_id')),
                'Live ' . $type . ' queue matches independent SQL');
        }
    } finally {
        if ($cache->key !== null) {
            $cache->remove($cache->key);
        }
    }

    $cohorts = array_values(array_filter($summary['rows'], static fn (array $row): bool =>
        (int)$row['store_id'] === $storeId && $row['origin'] === 'cart' && $row['currency'] === $currency));
    $check(count($cohorts) === 1, 'Report includes the synthetic cohort');
    $cohort = $cohorts[0];
    $since = strtotime($summary['since'] . ' UTC');
    $reportNow = $since + 90 * 86400;
    $hours = $settings->hours($storeId, 'sales');
    $overdueCutoff = $reportNow - $hours * 3600;
    $counts = array_fill_keys($statuses, 0);
    $overdue = ['submitted' => 0, 'countered' => 0];
    for ($i = 0; $i < 100000; $i++) {
        $status = $statuses[$i % count($statuses)];
        $updated = $now - (($i % 2160) + 1) * 3600;
        $created = $updated - 1800 * (count($paths[$status]) - 1);
        if ($created >= $since) {
            $counts[$status]++;
            if (isset($overdue[$status]) && $updated <= $overdueCutoff) {
                $overdue[$status]++;
            }
        }
    }
    $replied = array_sum($counts) - $counts['submitted'];
    $expectedMetrics = [
        'requests' => array_sum($counts),
        'reply_hours' => $hours,
        'first_turns' => array_sum($counts),
        'replies' => $replied,
        'first_on_time' => $replied,
        'first_waiting' => $counts['submitted'],
        'first_overdue' => $overdue['submitted'],
        'first_cancelled' => 0,
        'counter_turns' => $counts['accepted'] + $counts['countered'],
        'counter_replies' => $counts['accepted'],
        'counter_on_time' => $counts['accepted'],
        'counter_waiting' => $counts['countered'],
        'counter_overdue' => $overdue['countered'],
        'counter_cancelled' => 0,
        'offered' => $counts['accepted'] + $counts['countered'] + $counts['offered'],
        'revised' => $counts['accepted'],
    ];
    foreach ($expectedMetrics as $metric => $expected) {
        if ((int)$cohort[$metric] !== $expected) {
            throw new RuntimeException(sprintf('%s expected %d, got %s.', $metric, $expected, $cohort[$metric]));
        }
    }
    $check((float)$cohort['minutes'] === 30.0 && (float)$cohort['counter_minutes'] === 30.0,
        'Report counts and average timings match the synthetic negotiation history');
    printf("Peak PHP memory: %.1f MiB\n", memory_get_peak_usage(true) / 1048576);
} finally {
    $db->rollBack();
    if ($customerId) {
        $check(!(int)$db->fetchOne($db->select()->from($customerTable, 'COUNT(*)')->where('entity_id = ?', $customerId)),
            'Synthetic customer rolled back');
        $check(!(int)$db->fetchOne($db->select()->from($requestTable, 'COUNT(*)')->where('customer_id = ?', $customerId)),
            'Synthetic requests rolled back');
    }
    if ($firstId && $lastId) {
        $check(!(int)$db->fetchOne($db->select()->from($eventTable, 'COUNT(*)')->where('request_id >= ?', $firstId)
            ->where('request_id <= ?', $lastId)), 'Synthetic history rolled back');
    }
}
