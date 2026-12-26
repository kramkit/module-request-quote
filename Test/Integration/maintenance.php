<?php
declare(strict_types=1);

use KramKit\RequestQuote\Cron\Reminder\Send;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Guest\Challenge;
use KramKit\RequestQuote\Model\Notification\Mailer as NotificationMailer;
use KramKit\RequestQuote\Model\Reminder\Mailer;
use KramKit\RequestQuote\Model\Reminder\Queue;
use KramKit\RequestQuote\Model\Reminder\Settings;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\NullLogger;

if (PHP_SAPI !== 'cli' || $argc !== 3 || getenv('RFQ_MAINTENANCE_TEST') !== '1'
    || !getenv('RFQ_TEST_DB') || !ctype_digit($argv[2]) || (int)$argv[2] < 1
) {
    fwrite(STDERR, "Set RFQ_MAINTENANCE_TEST=1 and RFQ_TEST_DB, then supply a disposable Magento root and enabled store ID.\n");
    exit(1);
}
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('crontab');
$storeId = (int)$argv[2];
$requests = $om->get(Requests::class);
$db = $requests->connection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('RFQ_TEST_DB') || $db->getTransactionLevel() !== 0
    || !$om->get(Config::class)->isEnabled($storeId)
) {
    throw new RuntimeException('The disposable database, transaction state or enabled store does not match.');
}
$stores = $om->get(StoreManagerInterface::class);
$store = $stores->getStore($storeId);
if (!$store->isActive()) {
    throw new RuntimeException('The fixture requires an active store view.');
}

$queue = $om->get(Queue::class);
$fixtureTime = strtotime('2001-01-01 12:00:00 UTC');
$at = static fn (int $offset = 0): string => gmdate('Y-m-d H:i:s', $fixtureTime + $offset);
// Keep the test clock isolated from ordinary traffic and refuse to process any preexisting candidate.
foreach (['offered', 'submitted', 'countered'] as $status) {
    if ($queue->due($storeId, $status, $at(), 24, 1) !== []
        || $queue->due($storeId, $status, $at(300), 24, 1) !== []
    ) {
        throw new RuntimeException('Preexisting reminders are due in the test store at the fixture time.');
    }
}
if ($queue->retries($at(300), 1) !== []) {
    throw new RuntimeException('A preexisting reminder retry is due during the fixture window.');
}

$customerTable = $requests->table('customer_entity');
$guestTable = $requests->table('kramkit_rfq_guest');
$prefTable = $requests->table('kramkit_rfq_reminder_pref');
$requestTable = $requests->table('kramkit_rfq');
$reminderTable = $requests->table('kramkit_rfq_reminder');
$challengeTable = $requests->table('kramkit_rfq_guest_challenge');
$rateTable = $requests->table('kramkit_rfq_guest_rate');
foreach ([$challengeTable, $rateTable] as $table) {
    $engine = $db->fetchOne(
        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        [$table]
    );
    if (strtoupper((string)$engine) !== 'INNODB') {
        throw new RuntimeException('The temporary guest data requires an InnoDB table.');
    }
    if ((int)$db->fetchOne($db->select()->from($table, new Zend_Db_Expr('COUNT(*)'))) !== 0) {
        throw new RuntimeException('Use an isolated installation with empty guest challenge and throttle tables.');
    }
}

$nonce = bin2hex(random_bytes(12));
$email = static fn (string $role): string => 'rfq-' . $role . '-' . $nonce . '@example.test';
$check = static function (bool $condition, string $description): void {
    if (!$condition) {
        throw new RuntimeException($description);
    }
    echo "PASS  $description\n";
};
$clock = new class ($fixtureTime) extends DateTime {
    public function __construct(public int $timestamp) {}
    public function gmtTimestamp($input = null): int { return $this->timestamp; }
};
$config = new class ($storeId) extends Config {
    public function __construct(private readonly int $storeId) {}
    public function isEnabled(?int $storeId = null): bool { return $storeId === $this->storeId; }
    public function guestEnabled(int $storeId): bool { return $this->isEnabled($storeId); }
};
$settings = new class ($storeId) extends Settings {
    public function __construct(private readonly int $storeId) {}
    public function enabled(int $storeId): bool { return $storeId === $this->storeId; }
    public function hours(int $storeId, string $kind): int { return 24; }
};
$notificationMailer = new class extends NotificationMailer {
    public function __construct() {}
    public function isDisabled(int $storeId): bool { return false; }
};
$mailer = new class ($db) extends Mailer {
    public array $attempts = [];
    public array $allowed = [];
    public int $failOnce = 0;

    public function __construct(private readonly AdapterInterface $db) {}

    public function send(array $row, string $kind): void
    {
        $id = (int)$row['request_id'];
        $recipient = $row['buyer_email'] ?? null;
        if ($this->db->getTransactionLevel() !== 0 || ($this->allowed[$id] ?? null) !== [$kind, $recipient]) {
            throw new RuntimeException('Unexpected reminder, recipient or open database transaction.');
        }
        $this->attempts[$id] = ($this->attempts[$id] ?? 0) + 1;
        if ($id === $this->failOnce && $this->attempts[$id] === 1) {
            throw new RuntimeException('Synthetic transport failure.');
        }
    }
};
$job = new Send($queue, $settings, $config, $mailer, $notificationMailer, $stores,
    $om->get(LockManagerInterface::class), $clock, new NullLogger());
$buyerIds = $guestIds = $ids = [];
try {
    foreach (['buyer', 'opted-out'] as $role) {
        $db->insert($customerTable, ['email' => $email($role), 'store_id' => $storeId, 'website_id' => $store->getWebsiteId()]);
        $buyerIds[$role] = (int)$db->lastInsertId($customerTable);
    }
    $db->insert($prefTable, ['store_id' => $storeId, 'customer_id' => $buyerIds['opted-out'], 'enabled' => 0]);
    foreach (['guest' => 1, 'guest-opted-out' => 0] as $role => $enabled) {
        $db->insert($guestTable, [
            'store_id' => $storeId, 'email' => $email($role), 'reminders_enabled' => $enabled, 'created_at' => $at(-86400),
        ]);
        $guestIds[$role] = (int)$db->lastInsertId($guestTable);
    }
    $fixtures = [
        'buyer' => ['offered', 86400, 'buyer'],
        'too-early' => ['offered', 90000, 'buyer'],
        'expired' => ['offered', 0, 'buyer'],
        'opted-out' => ['offered', 3600, 'opted-out'],
        'guest' => ['offered', 3600, 'guest'],
        'guest-opted-out' => ['offered', 3600, 'guest-opted-out'],
        'submitted' => ['submitted', null, 'buyer'],
        'countered' => ['countered', null, 'buyer'],
        'legacy-sent' => ['offered', 3600, 'buyer'],
        'retry' => ['offered', 3600, 'buyer'],
        'stale-retry' => ['declined', null, 'buyer'],
        'interrupted' => ['offered', 3600, 'buyer'],
    ];
    foreach ($fixtures as $name => [$status, $expiry, $role]) {
        $key = substr(hash('sha256', $nonce . ':' . $name), 0, 32);
        $db->insert($requestTable, [
            'store_id' => $storeId, 'customer_id' => $buyerIds[$role] ?? null, 'guest_id' => $guestIds[$role] ?? null,
            'origin' => isset($guestIds[$role]) ? 'guest' : 'cart', 'submission_key' => $key,
            'submission_hash' => hash('sha256', $key), 'currency' => 'EUR', 'status' => $status, 'version' => 2,
            'created_at' => $at(-172800), 'updated_at' => $at(-86400), 'expires_at' => $expiry === null ? null : $at($expiry),
        ]);
        $ids[$name] = (int)$db->lastInsertId($requestTable);
    }
    foreach (['legacy-sent' => 'sent', 'retry' => 'pending', 'stale-retry' => 'pending', 'interrupted' => 'sending'] as $name => $status) {
        $db->insert($reminderTable, [
            'request_id' => $ids[$name], 'version' => $name === 'stale-retry' ? 1 : 2, 'kind' => 'buyer',
            'status' => $status, 'attempts' => 1, 'next_at' => $status === 'pending' ? $at() : null,
        ]);
    }
    $mailer->allowed = [
        $ids['buyer'] => ['buyer', $email('buyer')], $ids['guest'] => ['buyer', $email('guest')],
        $ids['retry'] => ['buyer', $email('buyer')], $ids['submitted'] => ['sales', null],
        $ids['countered'] => ['sales', null],
    ];
    $mailer->failOnce = $ids['countered'];
    $job->execute();
    $attempts = $mailer->attempts;
    $check(count($attempts) === 5 && max($attempts) === 1,
        'Only eligible customer, guest, sales and retry reminders reach transport, outside a transaction');
    $records = static fn (): array => $db->fetchAssoc($db->select()->from($reminderTable, ['request_id', 'status', 'attempts', 'next_at'])
        ->where('request_id IN (?)', array_values($ids)));
    $state = $records();
    $check($state[$ids['legacy-sent']]['status'] === 'sent' && (int)$state[$ids['legacy-sent']]['attempts'] === 1
        && $state[$ids['interrupted']]['status'] === 'sending'
        && $state[$ids['stale-retry']]['status'] === 'skipped'
        && $state[$ids['opted-out']]['status'] === 'skipped'
        && $state[$ids['guest-opted-out']]['status'] === 'skipped'
        && $state[$ids['retry']]['status'] === 'sent' && (int)$state[$ids['retry']]['attempts'] === 2
        && !isset($state[$ids['expired']]) && !isset($state[$ids['too-early']]),
        'Delivery history deduplicates upgrades while current ownership and deadlines determine eligibility');
    $legacyPending = $db->fetchOne($db->select()->from($requestTable, 'reminder_pending')
        ->where('request_id = ?', $ids['legacy-sent']));
    $check((int)$legacyPending === 0, 'Processed history leaves the indexed discovery set');
    $check($state[$ids['countered']]['status'] === 'pending' && $state[$ids['countered']]['next_at'] === $at(300),
        'The first transport failure records the five-minute retry');
    $job->execute();
    $check($mailer->attempts === $attempts, 'A repeated cron run neither duplicates delivery nor sends before retry time');
    $clock->timestamp += 300;
    $job->execute();
    ++$attempts[$ids['countered']];
    $state = $records();
    $check($mailer->attempts === $attempts && $state[$ids['countered']]['status'] === 'sent'
        && (int)$state[$ids['countered']]['attempts'] === 2, 'Only the failed delivery retries when due');

    $db->beginTransaction();
    try {
        $challenge = $om->get(Challenge::class);
        $now = time();
        $live = str_pad($nonce, 64, '0');
        for ($batch = 0; $batch < 5; ++$batch) {
            $challenges = $buckets = [];
            for ($index = $batch * 500; $index < min(2002, ($batch + 1) * 500); ++$index) {
                $key = str_pad($nonce . dechex($index), 64, '0', STR_PAD_LEFT);
                $challenges[] = ['challenge_hash' => $index === 0 ? $live : $key, 'store_id' => $storeId,
                    'email' => $email('cleanup'), 'code_hash' => str_repeat('f', 64),
                    'expires_at' => $index === 0 ? $now + 600 : $now - 600];
                $buckets[] = ['bucket_hash' => $index === 0 ? $live : $key,
                    'window_start' => $index === 0 ? $now : $now - 7200, 'attempts' => 1];
            }
            $db->insertMultiple($challengeTable, $challenges);
            $db->insertMultiple($rateTable, $buckets);
        }
        $count = static fn (string $table): int => (int)$db->fetchOne($db->select()->from($table, new Zend_Db_Expr('COUNT(*)')));
        $challenge->cleanup();
        $check($count($challengeTable) === 2 && $count($rateTable) === 2,
            'The first cleanup deletes at most 2,000 expired rows per table');
        $challenge->cleanup();
        $check($db->fetchCol($db->select()->from($challengeTable, 'challenge_hash')) === [$live]
            && $db->fetchCol($db->select()->from($rateTable, 'bucket_hash')) === [$live],
            'A later cleanup drains the backlog and preserves the live challenge and throttle');
    } finally {
        $db->rollBack();
    }
    $check($count($challengeTable) === 0 && $count($rateTable) === 0, 'Synthetic guest data rolled back');
} finally {
    if ($ids !== []) {
        $db->delete($requestTable, ['request_id IN (?)' => array_values($ids)]);
    }
    if ($guestIds !== []) {
        $db->delete($guestTable, ['guest_id IN (?)' => array_values($guestIds)]);
    }
    if ($buyerIds !== []) {
        $db->delete($customerTable, ['entity_id IN (?)' => array_values($buyerIds)]);
    }
}
