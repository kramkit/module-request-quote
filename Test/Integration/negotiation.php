<?php
declare(strict_types=1);

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\CartSnapshot;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\OfferCalculator;
use KramKit\RequestQuote\Model\Query;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use KramKit\RequestQuote\Model\Workflow;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

if (PHP_SAPI !== 'cli' || $argc !== 3 || !getenv('RFQ_TEST_DB') || (int)$argv[2] < 1) {
    fwrite(STDERR, "Set RFQ_TEST_DB and supply a disposable Magento root and enabled store view ID.\n");
    exit(1);
}
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$storeId = (int)$argv[2];
$config = $om->get(Config::class);
$requests = $om->get(Requests::class);
$db = $requests->connection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('RFQ_TEST_DB') || !$config->isEnabled($storeId)) {
    throw new RuntimeException('The test database or store configuration does not match.');
}

$check = static function (bool $condition, string $description): void {
    if (!$condition) {
        throw new RuntimeException($description);
    }
    echo "PASS  $description\n";
};
$db->beginTransaction();
try {
    $customerTable = $requests->table('customer_entity');
    $website = (int)$db->fetchOne(
        $db->select()->from($requests->table('store'), 'website_id')->where('store_id = ?', $storeId)
    );
    $db->insert($customerTable, [
        'email' => 'buyer-' . bin2hex(random_bytes(8)) . '@example.test',
        'store_id' => $storeId,
        'website_id' => $website,
    ]);
    $buyerId = (int)$db->lastInsertId($customerTable);
    // Only identity and the cart capture boundary are fixtures. All writes and reads use real Magento storage.
    $access = new class ($storeId, $buyerId) extends Access {
        public function __construct(public int $storeId, public int $customerId)
        {
        }

        public function buyer(): array
        {
            return ['store_id' => $this->storeId, 'customer_id' => $this->customerId];
        }

        public function seller(bool $manage = false): int
        {
            return 1;
        }

        public function requireEnabled(int $storeId): void
        {
        }
    };
    $cart = new class extends CartSnapshot {
        public int $reads = 0;

        public function __construct()
        {
        }

        public function preview(): array
        {
            $this->reads++;
            return [
                'currency' => 'EUR',
                'fingerprint' => str_repeat('a', 64),
                'items' => [
                    ['product_id' => 11, 'sku' => 'A', 'name' => 'Fasteners', 'options' => '', 'qty' => '3.0000'],
                    ['product_id' => 12, 'sku' => 'B', 'name' => 'Handle', 'options' => 'Finish: Oak', 'qty' => '2.0000'],
                ],
            ];
        }
    };
    $identity = $om->get(\KramKit\RequestQuote\Model\Guest\Identity::class);
    $query = new Query($requests, $access, $config, $identity);
    // Exercise the optional agreement-only mode independently of order placement.
    $manual = new class ($config) extends Config {
        public function __construct(private Config $delegate)
        {
        }

        public function marginEnabled(int $storeId): bool
        {
            // The two synthetic lines in this workflow fixture have no catalog cost records.
            return false;
        }

        public function checkoutEnabled(int $storeId): bool
        {
            return false;
        }

        public function dailyLimit(int $storeId): int
        {
            return $this->delegate->dailyLimit($storeId);
        }

        public function notificationsEnabled(int $storeId): bool
        {
            return false;
        }
    };
    $workflow = new Workflow(
        $access,
        $manual,
        $cart,
        new OfferCalculator(),
        $requests,
        $om->get(\KramKit\RequestQuote\Model\Basket\Eligibility::class),
        $om->get(\KramKit\RequestQuote\Model\Basket\Storage::class),
        $om->get(\KramKit\RequestQuote\Model\Basket\Items::class),
        $identity,
        $om->get(\KramKit\RequestQuote\Model\Guest\Cart::class),
        $om->create(\KramKit\RequestQuote\Model\Margin\Guard::class, ['config' => $manual]),
        $om->get(\KramKit\RequestQuote\Model\Margin\Approval::class)
    );
    $token = bin2hex(random_bytes(16));
    $fingerprint = str_repeat('a', 64);
    $id = $workflow->submit($fingerprint, $token, 'Two lots');
    $check($workflow->submit($fingerprint, $token, 'Two lots') === $id && $cart->reads === 1, 'Idempotent submission');
    $check($query->forBuyer(1)['total'] === 1, 'One request in the buyer inbox');
    $access->storeId++;
    try {
        $query->getForBuyer($id);
        throw new RuntimeException('A different store returned this request.');
    } catch (NoSuchEntityException) {
        $check($query->forBuyer(1)['total'] === 0, 'Store isolation');
    }
    $access->storeId = $storeId;
    $access->customerId++;
    $check($query->forBuyer(1)['total'] === 0, 'Customer isolation');
    $access->customerId = $buyerId;
    $itemIds = array_column($query->getForAdmin($id)['items'], 'item_id');
    $workflow->review($id, 1, 'offer', array_combine($itemIds, ['12', '75']), 14, 'Initial offer');
    try {
        $workflow->respond($id, 2, 'decline', '', [
            ['item_id' => (int)$itemIds[0], 'note' => 'Packaging'],
        ]);
        throw new RuntimeException('A decline incorrectly accepted line feedback.');
    } catch (LocalizedException) {
        $check((int)$query->getForBuyer($id)['version'] === 2, 'A decline rejects line feedback');
    }
    $workflow->respond($id, 2, 'counter', '', [
        ['item_id' => (int)$itemIds[0], 'unit_price' => '10', 'note' => 'Delivery to Zürich'],
        ['item_id' => (int)$itemIds[1], 'unit_price' => '70'],
    ]);
    $counter = $query->getForAdmin($id);
    $check($counter['items'][0]['counter_price'] === '10.0000' && $counter['items'][0]['unit_price'] === '12.0000'
        && $counter['subtotal'] === '186.0000', 'Suggested unit prices are separate from the seller offer');
    $workflow->review($id, 3, 'offer', array_combine($itemIds, ['10', '70']), 14, 'Revised offer');
    $result = $query->getForBuyer($id);
    $check($result['subtotal'] === '170.0000' && $result['history'][1]['subtotal'] === '186.0000', 'Offer history');
    $check($result['items'][0]['counter_price'] === null
        && $result['history'][2]['counter_lines'][$itemIds[0]]['note'] === 'Delivery to Zürich',
        'Revised offer keeps prior line feedback only in history');
    $check($result['items'][1]['row_total'] === '140.0000', 'Extended line amount');
    $check(!isset($result['history'][1]['actor_id']) && !isset($result['submission_key']), 'Private fields excluded');
    $workflow->respond($id, 4, 'accept', '');
    $result = $query->getForAdmin($id);
    $check($result['status'] === 'accepted' && count($result['history']) === 5, 'Acceptance and revision order');
    try {
        $workflow->respond($id, 2, 'accept', '');
        throw new RuntimeException('A stale action was accepted.');
    } catch (LocalizedException) {
        $check((int)$query->getForBuyer($id)['version'] === 5, 'Stale response rejected');
    }
} finally {
    $db->rollBack();
}
$check(!$db->fetchOne($db->select()->from($customerTable, 'entity_id')->where('entity_id = ?', $buyerId)), 'Rollback');
