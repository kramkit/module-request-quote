<?php
declare(strict_types=1);

use KramKit\RequestQuote\Console\Command\HostedPaymentRecheck;
use KramKit\RequestQuote\Model\Checkout\Checkout;
use KramKit\RequestQuote\Model\Payment\Gateway;
use KramKit\RequestQuote\Model\Payment\Hosted;
use KramKit\RequestQuote\Model\Payment\Method;
use KramKit\RequestQuote\Model\Payment\ReconciliationBusyException;
use KramKit\RequestQuote\Model\Payment\Settings;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\Backend\Database;
use Magento\Framework\Lock\LockBackendFactory;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

if (PHP_SAPI !== 'cli' || $argc !== 4 || !getenv('RFQ_TEST_DB') || getenv('RFQ_PLACE_TEST_ORDER') !== '1'
    || !preg_match('/^[1-9][0-9]*$/D', $argv[2]) || !in_array($argv[3], ['paid', 'expired'], true)
) {
    fwrite(STDERR, "Enable test orders and supply a disposable root, fresh offer ID and paid or expired.\n");
    exit(1);
}
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$om->configure($om->get(ConfigLoaderInterface::class)->load('frontend'));
$requests = $om->get(Requests::class);
$db = $requests->connection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('RFQ_TEST_DB') || !interface_exists(ClientInterface::class)) {
    throw new RuntimeException('Use the expected disposable database and install the Stripe SDK.');
}
$id = (int)$argv[2];
$row = $requests->get($requests->select(null), $id);
$store = (int)$row['store_id'];
$om->get(StoreManagerInterface::class)->setCurrentStore($store);
$settings = $om->get(Settings::class);
$email = $db->fetchOne($db->select()->from($requests->table('customer_entity'), 'email')
    ->where('entity_id = ?', (int)$row['customer_id']));
if ($settings->live($store) || !$settings->enabled($store) || !str_ends_with((string)$email, '@example.test')
    || $row['status'] !== 'offered' || $row['order_id'] !== null
) {
    throw new RuntimeException('Use test mode and an unconverted synthetic offer.');
}

// Replace the SDK transport for this CLI process. No provider requests leave the installation.
$transport = new class implements ClientInterface {
    public array $session = [];
    public string $accountId = '';
    public bool $ready = false;
    public int $checkoutCalls = 0;

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        if ($method === 'get' && $absUrl === 'https://api.stripe.com/v1/account') {
            return $this->response(['object' => 'account', 'id' => $this->accountId, 'charges_enabled' => $this->ready]);
        }
        $endpoint = 'https://api.stripe.com/v1/checkout/sessions';
        if ($method === 'post' && $absUrl === $endpoint) {
            if ($this->session || !in_array('Idempotency-Key: rfq-' . $params['client_reference_id'], $headers, true)) {
                throw new RuntimeException('Unexpected duplicate session or missing idempotency key.');
            }
            if (($params['allowed_payment_method_types'] ?? null) !== ['card']
                || ($params['adaptive_pricing']['enabled'] ?? null) !== 'false'
                || array_key_exists('payment_method_types', $params)
            ) {
                throw new RuntimeException('Expected the Stripe Checkout card allowlist.');
            }
            $price = $params['line_items'][0]['price_data'];
            $id = 'cs_test_' . bin2hex(random_bytes(12));
            $this->session = [
                'object' => 'checkout.session', 'id' => $id, 'mode' => $params['mode'], 'livemode' => false,
                'client_reference_id' => $params['client_reference_id'], 'amount_total' => (int)$price['unit_amount'],
                'currency' => $price['currency'], 'payment_status' => 'unpaid', 'status' => 'open',
                'url' => 'https://checkout.stripe.com/c/pay/' . $id,
            ];
        } elseif ($method !== 'get' || !$this->session || $absUrl !== $endpoint . '/' . $this->session['id']) {
            throw new RuntimeException('Unexpected provider operation.');
        }
        $this->checkoutCalls++;
        return $this->response($this->session);
    }

    private function response(array $data): array
    {
        return [json_encode($data, JSON_THROW_ON_ERROR), 200, ['Request-Id' => 'req_fixture']];
    }
};
ApiRequestor::setHttpClient($transport);
$om->get(Session::class)->setCustomerId((int)$row['customer_id']);
$checkout = $om->get(Checkout::class);
$hosted = $om->get(Hosted::class);
$choices = ['payment_method' => Method::CODE];
$version = (int)$row['version'];
$unavailable = $checkout->review($id, $version, $choices);
if ($unavailable['token'] !== '' || $unavailable['notice'] === '') {
    throw new RuntimeException('Unavailable card account received a confirmation token.');
}
$transport->accountId = 'acct_fixture';
$transport->ready = !Settings::isClaimableTestKey($settings->key($store));
$review = $checkout->review($id, $version, $choices);
if (!$review['token'] || $review['choices']['payment_method'] !== Method::CODE) {
    throw new RuntimeException('Prepare saved addresses, valid totals, carrier and card settings.');
}
$confirm = static fn(): int => $checkout->place(
    $id,
    $version,
    $review['choices'],
    $review['token'],
    array_keys($review['agreements'])
);
$orderId = $confirm();
$order = $om->get(OrderRepositoryInterface::class)->get($orderId);
if ($order->canCancel() || $order->canInvoice() || $order->canShip() || $order->canHold()
    || $order->getState() !== 'pending_payment' || $confirm() !== $orderId
) {
    throw new RuntimeException('The pending order is unprotected.');
}
$recheck = new CommandTester($om->get(HostedPaymentRecheck::class));
if ($recheck->execute(['--order-id' => [(string)$orderId]]) !== Command::SUCCESS
    || !str_contains($recheck->getDisplay(), 'Payment state pending')
    || $recheck->execute(['--request-id' => [(string)$id], '--reconcile' => true]) !== Command::FAILURE
    || $transport->checkoutCalls !== 0
) {
    throw new RuntimeException('Pending inspection or the missing-session guard contacted Stripe.');
}
if (getenv('RFQ_TEST_RETENTION') === '1') {
    // Only for isolated InnoDB fixtures. Simulate the native account deletion cascade and roll it back.
    if ($db->getTransactionLevel() !== 0 || $db->fetchOne(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"
        . " AND table_type = 'BASE TABLE' AND engine <> 'InnoDB'"
    ) != 0) {
        throw new RuntimeException('Use transactional test tables for the account retention check.');
    }
    $customerId = (int)$row['customer_id'];
    $db->beginTransaction();
    try {
        $db->update($requests->table('kramkit_rfq'), ['order_version' => 0], ['request_id = ?' => $id]);
        if ($hosted->operatorState($orderId, null) !== null) {
            throw new RuntimeException('An inconsistent request and order link was accepted.');
        }
        $db->delete($requests->table('customer_entity'), ['entity_id = ?' => $customerId, 'email = ?' => $email]);
        $byOrder = $hosted->operatorState($orderId, null);
        if ($db->fetchOne($requests->select(null)->where('r.request_id = ?', $id)) !== false
            || !$byOrder || $byOrder['request_id'] !== $id || $byOrder['order_id'] !== $orderId
            || $byOrder !== $hosted->operatorState(null, $id) || $transport->checkoutCalls !== 0
        ) {
            throw new RuntimeException('The retained order could not be inspected after account deletion.');
        }
    } finally {
        $db->rollBack();
    }
    if ($hosted->buyerState($id) !== 'pending') {
        throw new RuntimeException('The account retention check did not roll back.');
    }
    echo "PASS  Retained payment inspection after account deletion and rollback.\n";
}
$url = $hosted->redirectForBuyer($id);
if (!$url || $hosted->redirectForBuyer($id) !== $url || $hosted->buyerState($id) !== 'open') {
    throw new RuntimeException('The session was not resumed.');
}
$transport->session['status'] = $argv[3] === 'paid' ? 'complete' : 'expired';
$transport->session['payment_status'] = $argv[3] === 'paid' ? 'paid' : 'unpaid';
$transport->session['payment_intent'] = $argv[3] === 'paid' ? 'pi_' . bin2hex(random_bytes(12)) : null;
$event = json_encode([
    'object' => 'event', 'type' => 'checkout.session.' . ($argv[3] === 'paid' ? 'completed' : 'expired'),
    'data' => ['object' => $transport->session],
], JSON_THROW_ON_ERROR);
$now = time();
$signature = 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $event, $settings->signingSecret($store));
$gateway = $om->get(Gateway::class);
try {
    $gateway->event($event . ' ', $signature, $store);
    throw new RuntimeException('A changed webhook passed verification.');
} catch (\Stripe\Exception\SignatureVerificationException) {
}
$session = $gateway->event($event, $signature, $store);
$transport->session['amount_total']++;
try {
    $hosted->notify($session, $store);
    throw new RuntimeException('An inconsistent provider amount was accepted.');
} catch (LocalizedException) {
    if ($hosted->buyerState($id) !== 'review') {
        throw new RuntimeException('Inconsistent payment was not flagged.');
    }
}
$calls = $transport->checkoutCalls;
$operator = ['--request-id' => [(string)$id], '--reconcile' => true];
if ($recheck->execute(['--order-id' => [(string)$orderId]]) !== Command::SUCCESS
    || !str_contains($recheck->getDisplay(), 'Payment state review') || $transport->checkoutCalls !== $calls
    || $recheck->execute($operator) !== Command::FAILURE || $hosted->buyerState($id) !== 'review'
    || $transport->checkoutCalls !== $calls + 1
    || str_contains($recheck->getDisplay(), $session['id'])
    || str_contains($recheck->getDisplay(), $session['client_reference_id'])
) {
    throw new RuntimeException('Operator output or mismatch handling failed.');
}

// Hold the same lock from another backend instance and, for the DB provider, another physical connection.
$deployment = $om->get(DeploymentConfig::class);
$otherResource = null;
if ($deployment->get('lock/provider', 'db') === 'db') {
    $otherResource = $om->create(ResourceConnection::class);
    $otherLock = $om->create(Database::class, [
        'resource' => $otherResource,
        'prefix' => $deployment->get('lock/config/prefix'),
    ]);
} else {
    $otherLock = $om->get(LockBackendFactory::class)->create();
}
$lockName = 'kramkit_rfq_payment_' . $orderId;
if (!$otherLock->lock($lockName, 0)) {
    throw new RuntimeException('Cannot acquire the independent fixture lock.');
}
$calls = $transport->checkoutCalls;
try {
    if ($recheck->execute($operator) !== Command::FAILURE
        || !str_contains($recheck->getDisplay(), 'already running')
        || $transport->checkoutCalls !== $calls
    ) {
        throw new RuntimeException('Concurrent operator reconciliation reached Stripe.');
    }
    // Model a missing local record of a provider session with a concurrently delivered signed notification.
    $db->update($requests->table('kramkit_rfq_payment'), [
        'session_id' => null,
        'next_at' => gmdate('Y-m-d H:i:s', time() - 60),
    ], ['order_id = ?' => $orderId]);
    try {
        $hosted->notify($session, $store);
        throw new RuntimeException('A busy webhook did not signal retry.');
    } catch (ReconciliationBusyException) {
        if ($transport->checkoutCalls !== $calls) {
            throw new RuntimeException('A busy webhook reached Stripe.');
        }
    }
} finally {
    $otherLock->unlock($lockName);
    $otherResource?->closeConnection();
}
$hosted->refresh($orderId);
if ($recheck->execute($operator) !== Command::FAILURE || $transport->checkoutCalls !== $calls
    || in_array($orderId, array_map('intval', $hosted->due()), true) || $hosted->buyerState($id) !== 'review'
) {
    throw new RuntimeException('Review without a stored session did not wait for a signed notification.');
}

// A retried signed event supplies the ID. Only the verified current provider response can settle the order.
$transport->session = array_replace($session, ['status' => 'open', 'payment_status' => 'unpaid']);
$hosted->notify($session, $store);
if ($hosted->buyerState($id) !== 'open' || $transport->checkoutCalls !== $calls + 1) {
    throw new RuntimeException('The verified webhook retry did not recover the missing session.');
}

$transport->session = $session;
if ($recheck->execute($operator) !== Command::SUCCESS || $transport->checkoutCalls !== $calls + 2
    || !str_contains($recheck->getDisplay(), 'Payment state ' . $argv[3])
    || $recheck->execute($operator) !== Command::SUCCESS || $transport->checkoutCalls !== $calls + 2
) {
    throw new RuntimeException('Verified operator reconciliation or replay failed.');
}
$hosted->notify($session, $store);
if ($transport->checkoutCalls !== $calls + 2) {
    throw new RuntimeException('A webhook replay issued another provider request.');
}
$invoiceCount = (int)$db->fetchOne($db->select()->from($requests->table('sales_invoice'), new Zend_Db_Expr('COUNT(*)'))
    ->where('order_id = ?', $orderId));
$final = $db->fetchRow($db->select()->from($requests->table('sales_order'))->where('entity_id = ?', $orderId));
if ($hosted->buyerState($id) !== $argv[3] || $invoiceCount !== (int)($argv[3] === 'paid')
    || ($argv[3] === 'paid' && $final['total_paid'] !== $final['grand_total'])
    || ($argv[3] === 'expired' && $final['state'] !== 'canceled')
) {
    throw new RuntimeException('Payment reconciliation failed.');
}
echo "PASS  Hosted payment {$argv[3]}, operator inspection and recheck, signed recovery, concurrent lock, and replay.\n";
