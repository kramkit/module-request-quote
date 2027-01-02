<?php
declare(strict_types=1);

use KramKit\RequestQuote\Model\Admin\SalesOffer;
use KramKit\RequestQuote\Model\Checkout\Checkout;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Backend\Model\Auth\Session as AdminSession;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\ProductFactory;
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Customer\Api\Data\RegionInterfaceFactory;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Directory\Model\RegionFactory;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Model\StockByWebsiteIdResolverInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\User\Model\User;

if (PHP_SAPI !== 'cli'
    || !preg_match('/^magento_test_[a-z0-9_]+$/D', (string)getenv('RFQ_TEST_DB'))
    || getenv('RFQ_PLACE_TEST_ORDER') !== '1'
    || !in_array($argv[3] ?? '', ['race', 'parallel-fixture', '--rfq', '--native'], true)
    || !preg_match('/^[1-9][0-9]*$/D', $argv[2] ?? '')
    || $argc !== 5
) {
    fwrite(STDERR, "Enable disposable database test orders and supply Magento root, store ID, race or parallel-fixture, and synthetic admin username.\n");
    exit(1);
}

require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$requests = $om->get(Requests::class);
$db = $requests->connection();
$connection = $db->getConfig();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('RFQ_TEST_DB')
    || !preg_match('/^(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]+)?$/D', (string)($connection['host'] ?? ''))
) {
    throw new RuntimeException('Wrong test database.');
}

$mode = $argv[3];
$worker = str_starts_with($mode, '--');
$area = $worker ? 'frontend' : 'adminhtml';
$om->get(State::class)->setAreaCode($area);
$om->configure($om->get(ConfigLoaderInterface::class)->load($area));
$stores = $om->get(StoreManagerInterface::class);
$storeId = (int)$argv[2];
$store = $stores->getStore($storeId);
$stores->setCurrentStore($store);
$websiteId = (int)$store->getWebsiteId();
$scope = $om->get(ScopeConfigInterface::class);
if (!$scope->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE, $storeId)
    || !$scope->isSetFlag('payment/checkmo/active', ScopeInterface::SCOPE_STORE, $storeId)
) {
    throw new RuntimeException('The store must disable mail and enable the offline Check / Money Order payment method.');
}

$check = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
$stockId = (int)$om->get(StockByWebsiteIdResolverInterface::class)->execute($websiteId)->getStockId();

if ($worker) {
    $id = (int)$argv[4];
    $customerId = 0;
    if ($mode === '--rfq') {
        $row = $requests->get($requests->select(null), $id);
        $customerId = (int)$row['customer_id'];
        $check((int)$row['store_id'] === $storeId && $row['status'] === 'offered' && !$row['order_id'],
            'The worker needs an unconverted offer in this store.');
    } else {
        $cart = $db->fetchRow($db->select()->from($requests->table('quote'), ['customer_id', 'store_id', 'is_active'])
            ->where('entity_id = ?', $id));
        $check($cart && (int)$cart['store_id'] === $storeId && (int)$cart['is_active'] === 1,
            'The worker needs an active standard cart in this store.');
        $customerId = (int)$cart['customer_id'];
        $method = $db->fetchOne($db->select()->from($requests->table('quote_payment'), 'method')
            ->where('quote_id = ?', $id));
        $check($method === 'checkmo', 'The standard cart must use offline checkmo.');
    }
    $email = $db->fetchOne($db->select()->from($requests->table('customer_entity'), 'email')
        ->where('entity_id = ?', $customerId));
    $check(str_ends_with((string)$email, '@example.test'), 'Only synthetic customers may place smoke-test orders.');
    $om->get(CustomerSession::class)->setCustomerId($customerId);
    if ($mode === '--rfq') {
        $service = $om->get(Checkout::class);
        $version = (int)$row['version'];
        $review = $service->review($id, $version, ['payment_method' => 'checkmo']);
        $check(!empty($review['token']) && $review['choices']['payment_method'] === 'checkmo',
            'RFQ review did not issue a confirmation for offline payment. ' . ($review['notice'] ?? ''));
        $place = static fn(): int => $service->place(
            $id, $version, $review['choices'], $review['token'], array_keys($review['agreements'])
        );
    } else {
        $management = $om->get(CartManagementInterface::class);
        $place = static fn(): int => (int)$management->placeOrder($id);
    }
    echo "ready\n";
    fflush(STDOUT);
    $deadline = (float)trim((string)fgets(STDIN));
    $check($deadline > microtime(true) && $deadline < microtime(true) + 5, 'Invalid shared start time.');
    time_sleep_until($deadline + ($mode === '--rfq' ? min(0.5, max(0.0, (float)getenv('RFQ_DELAY'))) : 0));
    $started = microtime(true);
    try {
        $result = ['order_id' => $place()];
    } catch (LocalizedException $e) {
        $messages = [];
        do {
            $messages[] = $e->getMessage();
        } while ($e = $e->getPrevious());
        $result = ['rejected' => $messages];
    }
    echo json_encode($result + ['start' => $started, 'end' => microtime(true)], JSON_THROW_ON_ERROR) . "\n";
    exit(0);
}

$config = $om->get(\KramKit\RequestQuote\Model\Config::class);
$check($config->salesEnabled($storeId) && $config->checkoutEnabled($storeId),
    'Enable RequestQuote, sales offers and offer checkout in the disposable store.');
$check(!$config->notificationsEnabled($storeId),
    'Disable RFQ notifications before creating the fixtures.');
$seller = $om->create(User::class)->loadByUsername($argv[4]);
$check($seller->getId() && $seller->getIsActive() && str_ends_with((string)$seller->getEmail(), '@example.test'),
    'Supply an active synthetic admin at example.test.');
$om->get(AdminSession::class)->setUser($seller);
$nonce = bin2hex(random_bytes(5));
$buyers = $om->get(CustomerRepositoryInterface::class);
$newBuyer = static function (string $role) use ($om, $buyers, $nonce, $storeId, $websiteId): array {
    $email = 'race-' . $role . '-' . $nonce . '@example.test';
    $buyer = $om->get(CustomerInterfaceFactory::class)->create();
    $buyer->setWebsiteId($websiteId)->setStoreId($storeId)->setGroupId(1)
        ->setFirstname('Morgan')->setLastname('Fixture')->setEmail($email);
    $buyer = $buyers->save($buyer);
    $regionId = (int)$om->get(RegionFactory::class)->create()->loadByCode('CA', 'US')->getId();
    $region = $om->get(RegionInterfaceFactory::class)->create();
    $region->setRegionId($regionId)->setRegionCode('CA')->setRegion('California');
    $address = $om->get(AddressInterfaceFactory::class)->create();
    $address->setCustomerId((int)$buyer->getId())->setFirstname('Morgan')->setLastname('Fixture')
        ->setStreet(['100 Example Avenue'])->setCity('San Jose')->setRegion($region)->setRegionId($regionId)
        ->setPostcode('95113')->setCountryId('US')->setTelephone('4085550100')
        ->setIsDefaultBilling(true)->setIsDefaultShipping(true);
    return [$buyer, $om->get(AddressRepositoryInterface::class)->save($address)];
};

$products = $om->get(ProductRepositoryInterface::class);
$newProduct = static function (string $sku) use ($om, $products, $websiteId) {
    $product = $om->get(ProductFactory::class)->create();
    $attributeSet = $om->get(EavConfig::class)->getEntityType('catalog_product')->getDefaultAttributeSetId();
    $product->setSku($sku)->setName('Averon ' . $sku)->setTypeId('virtual')
        ->setAttributeSetId($attributeSet)->setPrice('25.00')->setTaxClassId(0)->setStatus(1)
        ->setVisibility(4)->setWebsiteIds([$websiteId])->setStoreId(0)->setStockData([
            'use_config_manage_stock' => 0, 'manage_stock' => 1, 'is_in_stock' => 1,
            'use_config_backorders' => 0, 'backorders' => 0, 'qty' => 1,
        ]);
    return $products->save($product);
};
$sku = 'race-' . $nonce;
$product = $newProduct($sku);
$cartProduct = $mode === 'race' ? $product : $newProduct('race-cart-' . $nonce);
$salable = $om->get(GetProductSalableQtyInterface::class);
$check(abs($salable->execute($sku, $stockId) - 1.0) < 0.0001,
    'The catalog fixture must start with precisely one salable unit. Check indexing and stock configuration.');

[$rfqBuyer, $rfqAddress] = $newBuyer('rfq');
[$cartBuyer, $cartAddress] = $mode === 'race' ? $newBuyer('native') : [$rfqBuyer, $rfqAddress];
$fields = [
    'email' => $rfqBuyer->getEmail(), 'store_id' => (string)$storeId, 'days' => '7',
    'lines' => $sku . ',1,25.00', 'message' => 'Synthetic offline checkout fixture.',
];
$sales = $om->get(SalesOffer::class);
$stores->setCurrentStore(0);
$requestId = $sales->publish($fields, $sales->preview($fields), bin2hex(random_bytes(16)));
$stores->setCurrentStore($store);
$cartId = $om->get(CartManagementInterface::class)->createEmptyCartForCustomer((int)$cartBuyer->getId());
$carts = $om->get(CartRepositoryInterface::class);
$cart = $carts->getActive($cartId);
$cart->getBillingAddress()->importCustomerAddressData($cartAddress)->setSaveInAddressBook(0);
$cart->setCheckoutMethod('customer')->setCustomerIsGuest(false);
$line = $cart->addProduct($products->get($cartProduct->getSku(), false, $storeId, true), 1);
$check($line instanceof \Magento\Quote\Model\Quote\Item && !$line->getHasError(), 'Failed to add the standard cart item.');
$cart->collectTotals();
$cart->getPayment()->importData(['method' => 'checkmo']);
$carts->save($cart);

$fixture = ['request_id' => $requestId, 'cart_id' => $cartId, 'sku' => $sku, 'stock_id' => $stockId];
if ($mode === 'parallel-fixture') {
    echo json_encode($fixture, JSON_THROW_ON_ERROR) . "\n";
    exit(0);
}

$jobs = [];
try {
    foreach (['--rfq' => $requestId, '--native' => $cartId] as $path => $id) {
        $process = proc_open(
            [PHP_BINARY, '-dmemory_limit=1G', '-dsendmail_path=' . ini_get('sendmail_path'),
                __FILE__, BP, (string)$storeId, $path, (string)$id],
            [['pipe', 'r'], ['pipe', 'w'], STDERR],
            $pipes
        );
        $check(is_resource($process), 'Failed to launch the ' . $path . ' checkout worker.');
        stream_set_timeout($pipes[1], 90);
        $jobs[$path] = ['process' => $process, 'input' => $pipes[0], 'output' => $pipes[1]];
    }
    foreach ($jobs as $path => $job) {
        $check(trim((string)fgets($job['output'])) === 'ready', $path . ' did not prepare a valid checkout.');
    }
    $signal = sprintf('%.6F', microtime(true) + 1.0) . "\n";
    foreach ($jobs as $job) {
        $check(fwrite($job['input'], $signal) === strlen($signal), 'Could not release the checkout barrier.');
        fclose($job['input']);
    }
    $results = [];
    foreach ($jobs as $path => $job) {
        $results[$path] = json_decode((string)fgets($job['output']), true, 8, JSON_THROW_ON_ERROR);
        fclose($job['output']);
        $check(proc_close($job['process']) === 0, $path . ' checkout worker exited unsuccessfully.');
    }
} finally {
    foreach ($jobs as $job) {
        foreach (['input', 'output'] as $pipe) {
            if (is_resource($job[$pipe])) {
                fclose($job[$pipe]);
            }
        }
        if (is_resource($job['process'])) {
            proc_terminate($job['process']);
            proc_close($job['process']);
        }
    }
}

echo json_encode($fixture + ['attempts' => $results], JSON_THROW_ON_ERROR) . "\n";
$check(max(array_column($results, 'start')) < min(array_column($results, 'end')),
    'Checkout operations did not overlap.');
$winning = array_filter($results, static fn(array $result): bool => ($result['order_id'] ?? 0) > 0);
$check(count($winning) === 1, 'Expected exactly one checkout to succeed.');
$winner = array_key_first($winning);
$loser = $winner === '--rfq' ? '--native' : '--rfq';
$check((bool)preg_match('/not enough items|quantity|requested qty|out of stock|unavailable|salable|availability/i',
    implode(' ', $results[$loser]['rejected'] ?? [])), 'The competing checkout did not report an inventory rejection.');

$orders = $db->fetchAll($db->select()->from($requests->table('sales_order'), [
    'entity_id', 'increment_id', 'customer_id', 'quote_id', 'kramkit_rfq_id',
])->where('customer_id IN (?)', [$rfqBuyer->getId(), $cartBuyer->getId()]));
$check(count($orders) === 1 && (int)$orders[0]['entity_id'] === $winning[$winner]['order_id'],
    'Exactly one persisted order must belong to the two synthetic buyers.');
$order = $orders[0];
$items = $db->fetchAll($db->select()->from($requests->table('sales_order_item'), ['sku', 'qty_ordered'])
    ->where('order_id = ?', $order['entity_id']));
$check(count($items) === 1 && $items[0]['sku'] === $sku && (float)$items[0]['qty_ordered'] === 1.0,
    'The winning order must contain the single unit.');
$final = $requests->get($requests->select(null), $requestId);
$cartActive = (int)$db->fetchOne($db->select()->from($requests->table('quote'), 'is_active')
    ->where('entity_id = ?', $cartId));
if ($winner === '--rfq') {
    $check($final['status'] === 'ordered' && (int)$final['order_id'] === (int)$order['entity_id']
        && (int)$order['kramkit_rfq_id'] === $requestId && (int)$order['customer_id'] === (int)$rfqBuyer->getId()
        && $cartActive === 1, 'RFQ linkage or preservation of the unsuccessful standard cart failed.');
} else {
    $check($final['status'] === 'offered' && $final['order_id'] === null && $order['kramkit_rfq_id'] === null
        && (int)$order['quote_id'] === $cartId && (int)$order['customer_id'] === (int)$cartBuyer->getId()
        && $cartActive === 0, 'Native order linkage or preservation of the unsuccessful offer failed.');
}

$reservations = $db->fetchAll($db->select()->from($requests->table('inventory_reservation'), [
    'stock_id', 'quantity', 'metadata',
])->where('sku = ?', $sku));
$check(count($reservations) === 1 && (int)$reservations[0]['stock_id'] === $stockId
    && (float)$reservations[0]['quantity'] === -1.0, 'Expected exactly one negative unit reservation on the website stock.');
$metadata = json_decode($reservations[0]['metadata'], true, 6, JSON_THROW_ON_ERROR);
// Synchronous MSI can record the reservation before the order receives its database ID.
$check(($metadata['event_type'] ?? '') === 'order_placed' && ($metadata['object_type'] ?? '') === 'order'
    && in_array((string)($metadata['object_id'] ?? ''), ['', (string)$order['entity_id']], true)
    && (string)($metadata['object_increment_id'] ?? '') === (string)$order['increment_id'],
    'The reservation must identify the winning order by its increment ID.');
$check(abs($salable->execute($sku, $stockId)) < 0.0001, 'No units may remain salable after the winner reserves stock.');
echo "PASS  Overlapping checkout operations produced one linked order and one matching stock reservation.\n";
