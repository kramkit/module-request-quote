<?php
declare(strict_types=1);

use KramKit\RequestQuote\Model\Checkout\Checkout;
use KramKit\RequestQuote\Model\Payment\Hosted;
use KramKit\RequestQuote\Model\Payment\Method;
use KramKit\RequestQuote\Model\Payment\Protocol;
use KramKit\RequestQuote\Model\Payment\Settings;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Store\Model\StoreManagerInterface;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

final class StripeSandboxCheckFailure extends RuntimeException
{
}

function checkStripeSandbox(bool $condition, string $message): void
{
    if (!$condition) {
        throw new StripeSandboxCheckFailure($message);
    }
}

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$expectedDatabase = getenv('RFQ_TEST_DB');
$expectedAccount = getenv('RFQ_TEST_STRIPE_ACCOUNT');
$modes = [
    'expire', 'expire-webhook', 'start-paid', 'verify-open', 'verify-undelivered', 'verify-paid', 'reconcile-paid', 'cleanup',
];
if ($argc !== 4 || !$expectedDatabase || getenv('RFQ_PLACE_TEST_ORDER') !== '1'
    || !preg_match('/^acct_[a-zA-Z0-9]+$/D', (string)$expectedAccount)
    || !preg_match('/^[1-9][0-9]{0,9}$/D', $argv[2]) || (int)$argv[2] > 4294967295
    || !in_array($argv[3], $modes, true)
) {
    fwrite(STDERR, "Set RFQ_TEST_DB, RFQ_TEST_STRIPE_ACCOUNT, and RFQ_PLACE_TEST_ORDER=1.\n");
    fwrite(STDERR, "Supply MAGENTO_ROOT REQUEST_ID and one of " . implode(', ', $modes) . ".\n");
    exit(1);
}

// Report fixed diagnostics only. SDK exceptions can contain provider data.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');
$id = (int)$argv[2];
$mode = $argv[3];
$starting = in_array($mode, ['expire', 'expire-webhook', 'start-paid'], true);
$placementAttempted = false;
$phase = 'preflight';
try {
    $bootstrap = rtrim($argv[1], '/') . '/app/bootstrap.php';
    checkStripeSandbox(is_file($bootstrap), 'Supply an installed Magento root.');
    require $bootstrap;
    $om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    $requests = $om->get(Requests::class);
    $db = $requests->connection();
    checkStripeSandbox(
        $db->fetchOne('SELECT DATABASE()') === $expectedDatabase
            && $db === $om->get(ResourceConnection::class)->getConnection('sales')
            && $db->getTransactionLevel() === 0,
        'Use the expected disposable database for both quote and sales data.'
    );
    checkStripeSandbox(
        $db->isTableExists($requests->table('inventory_reservation')),
        'Enable Magento Inventory Management on the test installation.'
    );
    $om->get(State::class)->setAreaCode('frontend');
    $om->configure($om->get(ConfigLoaderInterface::class)->load('frontend'));

    $getRequest = static fn(): array => $requests->get($requests->select(null), $id);
    $request = $getRequest();
    $customerId = (int)$request['customer_id'];
    $store = (int)$request['store_id'];
    $email = $db->fetchOne($db->select()->from($requests->table('customer_entity'), 'email')
        ->where('entity_id = ?', $customerId));
    checkStripeSandbox(
        str_ends_with((string)$email, '@example.test') && $store > 0
            && ($starting
                ? $request['status'] === 'offered' && $request['order_id'] === null
                : $request['status'] === 'ordered' && (int)$request['order_id'] > 0),
        'Use a synthetic customer and an offer in the state required by this operation.'
    );
    $items = $requests->items($id);
    checkStripeSandbox(
        count($items) === 1 && preg_match('/^[1-9][0-9]*(?:\.0+)?$/D', (string)$items[0]['qty']) === 1,
        'Use one test SKU with a positive whole quantity.'
    );
    $item = $items[0];
    checkStripeSandbox(
        $db->fetchOne($db->select()->from($requests->table('catalog_product_entity'), 'type_id')
            ->where('entity_id = ?', (int)$item['product_id'])) === 'simple',
        'Use a simple physical test SKU with stock management enabled.'
    );

    $om->get(StoreManagerInterface::class)->setCurrentStore($store);
    $settings = $om->get(Settings::class);
    $key = $settings->key($store);
    $claimableTestKey = str_starts_with($key, 'rkcs_test_');
    checkStripeSandbox(
        !$settings->live($store) && $settings->enabled($store)
            && (str_starts_with($key, 'sk_test_') || $claimableTestKey),
        'Enable Stripe test mode with its SDK and configure the test secret key and signing secret.'
    );
    $phase = 'Stripe test account retrieval';
    $client = new StripeClient($key);
    $account = $client->accounts->retrieve();
    checkStripeSandbox(
        $account->id === $expectedAccount && ($account->charges_enabled === true || $claimableTestKey),
        'Use the expected Stripe account with charges enabled or a claimable Stripe CLI sandbox.'
    );
    $om->get(Session::class)->setCustomerId($customerId);
    $hosted = $om->get(Hosted::class);

    $getPayment = static function () use ($db, $requests, $getRequest, $customerId, $store, $hosted, $id): array {
        $orderId = (int)$getRequest()['order_id'];
        $payment = $db->fetchRow($db->select()->from(['p' => $requests->table('kramkit_rfq_payment')])
            ->joinInner(
                ['o' => $requests->table('sales_order')],
                'o.entity_id = p.order_id AND o.store_id = p.store_id',
                ['state', 'order_currency_code', 'grand_total', 'total_paid', 'increment_id']
            )
            ->where('p.order_id = ?', $orderId)->where('p.store_id = ?', $store)
            ->where('o.customer_id = ?', $customerId)->where('o.kramkit_rfq_id = ?', $id));
        checkStripeSandbox(
            $payment && !(bool)$payment['live'] && $hosted->operatorState($orderId, $id) !== null,
            'The linked test order or its payment record could not be verified.'
        );
        return $payment;
    };
    $retrieve = static function (array $payment) use ($client): array {
        checkStripeSandbox(
            preg_match('/^cs_test_[a-zA-Z0-9]+$/D', (string)$payment['session_id']) === 1,
            'A recorded Stripe test session is required. Check the genuine event delivery if the session is missing.'
        );
        $session = $client->checkout->sessions->retrieve($payment['session_id'])->toArray();
        $currency = $payment['order_currency_code'];
        $amount = Protocol::cents($currency, $payment['grand_total']);
        return [$session, Protocol::status($session, $payment, $amount, $currency)];
    };
    $orderRows = static fn(string $table, int $orderId): array =>
        $db->fetchAll($db->select()->from($requests->table($table))->where('order_id = ?', $orderId));
    $checkStock = static function (array $payment, bool $released) use ($db, $requests, $item): void {
        $reservations = $db->fetchAll($db->select()->from($requests->table('inventory_reservation'), [
            'stock_id', 'sku', 'quantity',
            'event' => new Zend_Db_Expr("JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.event_type'))"),
        ])->where("JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.object_type')) = 'order'")
            ->where("JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.object_increment_id')) = ?", $payment['increment_id'])
            ->order('reservation_id ASC'));
        $placed = $reservations[0] ?? null;
        $canceled = $reservations[1] ?? null;
        checkStripeSandbox(
            count($reservations) === ($released ? 2 : 1) && $placed['event'] === 'order_placed'
                && $placed['sku'] === $item['sku'] && bccomp($placed['quantity'], '-' . $item['qty'], 4) === 0
                && (!$released || ($canceled['event'] === 'order_canceled' && $canceled['sku'] === $placed['sku']
                    && $canceled['stock_id'] === $placed['stock_id']
                    && bccomp($canceled['quantity'], $item['qty'], 4) === 0)),
            'The expected inventory reservation and release could not be verified.'
        );
    };
    $expire = static function (bool $waitForEvent = false) use ($getPayment, $retrieve, $client, $hosted, $id, $orderRows, $checkStock): void {
        $payment = $getPayment();
        if ($payment['session_id'] === null && in_array($payment['status'], ['pending', 'checking'], true)) {
            // Hosted retries any uncertain creation with the original idempotency key and time limit.
            $hosted->redirectForBuyer($id);
            $payment = $getPayment();
        }
        [, $status] = $retrieve($payment);
        if ($status === 'open') {
            $client->checkout->sessions->expire($payment['session_id']);
            [, $status] = $retrieve($payment);
        }
        checkStripeSandbox($status === 'expired', 'Only a verified unpaid expiration can release this test order.');
        $orderId = (int)$payment['order_id'];
        if ($waitForEvent) {
            $until = hrtime(true) + 20_000_000_000;
            while ($getPayment()['status'] !== 'expired' && hrtime(true) < $until) {
                usleep(250000);
            }
        } else {
            $hosted->operatorRecheck($orderId, $id);
        }
        $closed = $getPayment();
        checkStripeSandbox(
            $closed['status'] === 'expired' && $closed['state'] === Order::STATE_CANCELED
                && !$orderRows('sales_invoice', $orderId),
            'The expired order was not canceled without an invoice.'
        );
        $checkStock($closed, true);
    };

    if ($starting) {
        $phase = 'offer review and confirmation';
        $checkout = $om->get(Checkout::class);
        $version = (int)$request['version'];
        $review = $checkout->review($id, $version, ['payment_method' => Method::CODE]);
        checkStripeSandbox($review['token'] !== '' && $review['choices']['payment_method'] === Method::CODE,
            'Prepare valid saved addresses, shipping, totals, and card settings for the offer.');
        $confirm = static fn(): int => $checkout->place(
            $id,
            $version,
            $review['choices'],
            $review['token'],
            array_keys($review['agreements'])
        );
        $placementAttempted = true;
        $orderId = $confirm();
        $payment = $getPayment();
        checkStripeSandbox(
            $payment['state'] === Order::STATE_PENDING_PAYMENT && $payment['status'] === 'pending'
                && $payment['session_id'] === null && $confirm() === $orderId,
            'The pending order or confirmation replay could not be verified.'
        );
        $checkStock($payment, false);

        $phase = 'Stripe Checkout creation and resumption';
        $url = $hosted->redirectForBuyer($id);
        $payment = $getPayment();
        [$session, $status] = $retrieve($payment);
        checkStripeSandbox(
            $status === 'open' && $payment['status'] === 'open'
                && ($session['adaptive_pricing']['enabled'] ?? null) === false
                && $url === Protocol::redirect($session['url'] ?? null, $session['id'])
                && $hosted->redirectForBuyer($id) === $url && $getPayment()['session_id'] === $payment['session_id'],
            'The verified open test session could not be resumed.'
        );
        echo "PASS  Stripe Checkout opened and resumed for Magento order entity ID $orderId.\n";
        if ($mode === 'start-paid') {
            echo "Sign in as the test buyer and open Check or Continue Payment for quote request $id.\n";
        }
    }

    if (in_array($mode, ['expire', 'expire-webhook', 'cleanup'], true)) {
        $phase = 'Stripe expiration and Magento reconciliation';
        $expire($mode === 'expire-webhook');
        echo "PASS  Stripe confirmed expiration, Magento canceled the unpaid order, and stock was released.\n";
    } elseif (in_array($mode, ['verify-open', 'verify-undelivered'], true)) {
        $phase = 'unsettled order verification';
        $payment = $getPayment();
        $orderId = (int)$payment['order_id'];
        [$session, $status] = $retrieve($payment);
        $open = $mode === 'verify-open';
        checkStripeSandbox(
            $payment['status'] === 'open' && $payment['state'] === Order::STATE_PENDING_PAYMENT
                && bccomp((string)($payment['total_paid'] ?? '0'), '0', 4) === 0
                && !$orderRows('sales_invoice', $orderId)
                && !array_filter($orderRows('sales_payment_transaction', $orderId),
                    static fn(array $transaction): bool => $transaction['txn_type'] === 'capture'),
            'Expected the original pending Magento order without a payment, invoice or capture.'
        );
        checkStripeSandbox(
            $status === ($open ? 'open' : 'paid')
                && ($session['payment_status'] ?? null) === ($open ? 'unpaid' : 'paid'),
            'The test session did not have the expected Stripe payment status.'
        );
        $checkStock($payment, false);
        echo $open
            ? "PASS  Stripe Checkout remains unpaid and resumable. Verify the decline in Stripe separately.\n"
            : "PASS  Stripe is paid while Magento is still awaiting confirmation with the original reservation.\n";
    } elseif (in_array($mode, ['verify-paid', 'reconcile-paid'], true)) {
        $phase = 'paid order verification';
        $payment = $getPayment();
        $orderId = (int)$payment['order_id'];
        $recheck = $mode === 'reconcile-paid' && $payment['status'] !== 'paid';
        if ($recheck) {
            [, $status] = $retrieve($payment);
            checkStripeSandbox($status === 'paid', 'Stripe has not verified payment for this test order.');
            $hosted->operatorRecheck($orderId, $id);
            $payment = $getPayment();
        }
        checkStripeSandbox($payment['status'] === 'paid',
            'Magento has not recorded payment. Check the delivery of the genuine Stripe webhook.');
        [$session, $status] = $retrieve($payment);
        $invoices = $orderRows('sales_invoice', $orderId);
        $captures = array_values(array_filter($orderRows('sales_payment_transaction', $orderId),
            static fn(array $transaction): bool => $transaction['txn_type'] === 'capture'));
        checkStripeSandbox(
            $status === 'paid' && count($invoices) === 1 && (int)$invoices[0]['state'] === Invoice::STATE_PAID
                && count($captures) === 1 && $captures[0]['txn_id'] === $session['payment_intent']
                && bccomp($invoices[0]['grand_total'], $payment['grand_total'], 4) === 0
                && bccomp((string)$payment['total_paid'], $payment['grand_total'], 4) === 0,
            'Stripe payment, the single capture, the invoice, and the paid total could not be matched.'
        );
        echo "PASS  Stripe verified payment for Magento order entity ID $orderId with one capture and paid invoice.\n";
        if ($recheck) {
            echo "PASS  Magento recorded the paid state after the operator recheck.\n";
        }
    }
} catch (Throwable $error) {
    $message = match (true) {
        $error instanceof StripeSandboxCheckFailure => $error->getMessage(),
        $error instanceof ApiErrorException && $error->getHttpStatus() !== null =>
            'Stripe returned HTTP ' . (int)$error->getHttpStatus() . '.',
        default => 'Check Magento and Stripe availability.',
    };
    fwrite(STDERR, "FAIL  $phase. $message\n");
    if ($placementAttempted) {
        try {
            if ($getRequest()['order_id'] !== null) {
                $expire();
                fwrite(STDERR, "CLEANUP  The unpaid order was canceled and stock was released.\n");
            }
        } catch (Throwable) {
            fwrite(STDERR, "CLEANUP  Unverified for request $id. Keep the database and resolve the payment state.\n");
        }
    }
    exit(1);
}
