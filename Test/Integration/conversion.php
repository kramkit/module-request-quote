<?php
declare(strict_types=1);

use KramKit\RequestQuote\Model\Checkout\Checkout;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Store\Model\StoreManagerInterface;

$parallel = getenv('RFQ_PARALLEL_CONFIRMATION') === '1';
$worker = $parallel && ($argv[3] ?? '') === '--worker';
if (PHP_SAPI !== 'cli' || $argc !== ($worker ? 4 : 3) || !getenv('RFQ_TEST_DB') || getenv('RFQ_PLACE_TEST_ORDER') !== '1'
    || !preg_match('/^[1-9][0-9]*$/D', $argv[2])
) {
    fwrite(STDERR, "Explicitly enable test orders and supply a disposable Magento root and test request ID.\n");
    exit(1);
}
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$om->configure($om->get(ConfigLoaderInterface::class)->load('frontend'));
$requests = $om->get(Requests::class);
$db = $requests->connection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('RFQ_TEST_DB')) {
    throw new RuntimeException('Wrong test database.');
}

$id = (int)$argv[2];
$request = $requests->get($requests->select(null), $id);
$customerId = (int)$request['customer_id'];
$email = $db->fetchOne($db->select()->from($requests->table('customer_entity'), 'email')
    ->where('entity_id = ?', $customerId));
if (!str_ends_with((string)$email, '@example.test') || !in_array($request['status'], ['offered', 'accepted'], true)
    || $request['order_id'] !== null
) {
    throw new RuntimeException('Use an unconverted offer for a synthetic buyer at example.test.');
}

$om->get(StoreManagerInterface::class)->setCurrentStore((int)$request['store_id']);
$om->get(Session::class)->setCustomerId($customerId);
$version = (int)$request['version'];
$service = $om->get(Checkout::class);
if ($worker) {
    // A separate connection and Magento process receive just this confirmation through a private pipe.
    echo "ready\n";
    $payload = json_decode((string)fgets(STDIN), true, 12, JSON_THROW_ON_ERROR);
    $om->get(Session::class)->setData('kramkit_rfq_reviews', [$payload['token'] => $payload['entry']]);
    $placed = $service->place($id, $version, $payload['choices'], $payload['token'], $payload['agreements']);
    echo $placed . "\n";
    exit(0);
}
$cart = static function () use ($requests, $db, $customerId): array {
    return $db->fetchAll(
        $db->select()->from(['q' => $requests->table('quote')], ['entity_id', 'grand_total', 'coupon_code'])
            ->joinLeft(['i' => $requests->table('quote_item')], 'q.entity_id = i.quote_id', [
                'item_id', 'sku', 'qty', 'price', 'custom_price', 'row_total',
            ])->where('q.customer_id = ?', $customerId)->where('q.is_active = 1')->order('i.item_id')
    );
};
$before = $cart();
$review = $service->review($id, $version, []);
if (!$review['token'] || !$before) {
    throw new RuntimeException('Prepare an active cart, saved address and eligible shipping and payment methods.');
}
$confirm = static fn(string $token): int => $service->place(
    $id,
    $version,
    $review['choices'],
    $token,
    array_keys($review['agreements'])
);
try {
    $confirm(bin2hex(random_bytes(32)));
    throw new RuntimeException('An invalid confirmation was accepted.');
} catch (LocalizedException) {
    if ($requests->get($requests->select(null), $id)['order_id'] !== null) {
        throw new RuntimeException('An order was linked before confirmation.');
    }
}

if ($parallel) {
    if (!in_array($review['choices']['payment_method'], ['checkmo', 'banktransfer', 'cashondelivery'], true)
        || !$om->get(\Magento\Framework\App\Config\ScopeConfigInterface::class)->isSetFlag(
            'system/smtp/disable',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
            (int)$request['store_id']
        )
    ) {
        throw new RuntimeException('Parallel confirmation requires offline payment and disabled mail.');
    }
    $payload = json_encode([
        'choices' => $review['choices'], 'agreements' => array_keys($review['agreements']),
        'token' => $review['token'], 'entry' => $om->get(Session::class)->getData('kramkit_rfq_reviews')[$review['token']],
    ], JSON_THROW_ON_ERROR);
    $process = proc_open(
        [PHP_BINARY, '-dmemory_limit=1G', '-dsendmail_path=' . ini_get('sendmail_path'),
            __FILE__, BP, (string)$id, '--worker'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Failed to start a second checkout process.');
    }
    try {
        stream_set_timeout($pipes[1], 90);
        if (trim((string)fgets($pipes[1])) !== 'ready' || fwrite($pipes[0], $payload . "\n") !== strlen($payload) + 1) {
            throw new RuntimeException('The second checkout process did not start.');
        }
        fclose($pipes[0]);
        $orderId = $confirm($review['token']);
        $concurrent = trim((string)fgets($pipes[1]));
    } finally {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $exit = proc_close($process);
    }
    if ($exit !== 0 || $concurrent !== (string)$orderId) {
        throw new RuntimeException('Concurrent confirmations did not return the same order.');
    }
    echo "PASS  Two independent confirmation processes returned the same order.\n";
} else {
    $orderId = $confirm($review['token']);
}
if ($orderId < 1 || $confirm($review['token']) !== $orderId || $before !== $cart()) {
    throw new RuntimeException('Order replay or shopping cart preservation failed.');
}
$final = $requests->get($requests->select(null), $id);
$orders = $db->fetchAll($db->select()->from($requests->table('sales_order'), [
    'entity_id', 'increment_id', 'customer_id', 'kramkit_rfq_version', 'subtotal', 'grand_total',
])->where('kramkit_rfq_id = ?', $id));
$accepted = $version + (int)($request['status'] === 'offered');
if (count($orders) !== 1 || (int)$orders[0]['entity_id'] !== $orderId
    || (int)$orders[0]['customer_id'] !== $customerId || (int)$orders[0]['kramkit_rfq_version'] !== $accepted
    || (int)$final['order_id'] !== $orderId || $final['order_increment_id'] !== $orders[0]['increment_id']
    || $final['status'] !== 'ordered' || (int)$final['order_version'] !== $accepted
    || $orders[0]['subtotal'] !== $request['subtotal'] || $orders[0]['grand_total'] !== $review['totals']['grand_total']
) {
    throw new RuntimeException('Order reconciliation failed.');
}
echo "PASS  One linked order, matching prices and totals, safe replay and unchanged active cart.\n";
