<?php
declare(strict_types=1);

use KramKit\RequestQuote\Model\Guest\Cart;
use KramKit\RequestQuote\Model\Guest\Challenge;
use KramKit\RequestQuote\Model\Guest\CodeMailer;
use KramKit\RequestQuote\Model\Guest\Identity;
use KramKit\RequestQuote\Model\Guest\Verification;
use KramKit\RequestQuote\Model\Query;
use KramKit\RequestQuote\Model\Reminder\Preference;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use KramKit\RequestQuote\Model\Workflow;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || $argc !== 5 || getenv('RFQ_GUEST_TEST') !== '1' || !getenv('RFQ_TEST_DB')
    || !preg_match('/^[1-9][0-9]{0,4}$/D', $argv[2]) || !filter_var($argv[3], FILTER_VALIDATE_EMAIL)
    || !str_ends_with($argv[3], '@example.test') || !preg_match('/^[a-z0-9_.-]+$/iD', $argv[4])
) {
    fwrite(STDERR, "Set RFQ_GUEST_TEST=1 and RFQ_TEST_DB, then supply root, store ID, test buyer email and SKU.\n");
    exit(1);
}
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$om->configure($om->get(ConfigLoaderInterface::class)->load('frontend'));
$requests = $om->get(Requests::class);
$db = $requests->connection();
$storeId = (int)$argv[2];
if ($db->fetchOne('SELECT DATABASE()') !== getenv('RFQ_TEST_DB') || $db->getTransactionLevel() !== 0
    || $db !== $om->get(\Magento\Framework\App\ResourceConnection::class)->getConnection('checkout')
) {
    throw new RuntimeException('Use the expected isolated database on one connection.');
}
$stores = $om->get(StoreManagerInterface::class);
$stores->setCurrentStore($storeId);
$store = $stores->getStore();
$buyer = $om->get(CustomerRepositoryInterface::class)->get($argv[3], (int)$store->getWebsiteId());
$customerId = (int)$buyer->getId();
$email = strtolower($buyer->getEmail());
$guestTable = $requests->table('kramkit_rfq_guest');
$existing = $db->select()->from($guestTable, 'guest_id')->where('store_id = ?', $storeId)->where('email = ?', $email);
$identity = $om->get(Identity::class);
if ($identity->customerId() || $identity->isVerified() || $db->fetchOne($existing)) {
    throw new RuntimeException('Use a clean session and a test account without an existing guest identity.');
}
$mail = new class ($email, $storeId) extends CodeMailer {
    public ?string $lastCode = null;

    public function __construct(private string $recipient, private int $store) {}

    public function send(int $storeId, string $email, #[SensitiveParameter] string $code): bool
    {
        if ($email !== $this->recipient || $storeId !== $this->store || !preg_match('/^[0-9]{8}$/D', $code)) {
            throw new RuntimeException('Unexpected verification recipient or code format.');
        }
        $this->lastCode = $code;
        return true;
    }
};
$verification = $om->create(Verification::class, [
    'challenge' => $om->create(Challenge::class, ['mailer' => $mail]),
]);
$preference = $om->get(Preference::class);
$query = $om->get(Query::class);
$workflow = $om->get(Workflow::class);
$db->beginTransaction();
try {
    $verification->send($email);
    $token = $identity->pending();
    if (!$token || !$mail->lastCode || $verification->confirm('invalid', $token) !== null
        || $identity->isVerified() || !$verification->confirm($mail->lastCode, $token)
        || !$identity->isVerified()
    ) {
        throw new RuntimeException('Guest verification failed.');
    }
    $guestId = $identity->scope()['guest_id'];
    $preference->setGuestEnabled($guestId, $storeId, false);
    $cart = $om->create(Quote::class);
    $cart->setStore($store)->setCustomerIsGuest(true)->setIsActive(true);
    $item = $cart->addProduct($om->get(ProductRepositoryInterface::class)->get($argv[4], false, $storeId, true), 1);
    if (is_string($item) || $cart->getHasError()) {
        throw new RuntimeException('Use a salable standalone SKU.');
    }
    $cart->collectTotals();
    $om->get(CartRepositoryInterface::class)->save($cart);
    $om->get(CheckoutSession::class)->setQuoteId($cart->getId());
    $preview = $om->get(Cart::class)->preview();
    $key = bin2hex(random_bytes(16));
    $submit = static fn(): int => $workflow->submitGuest($preview['fingerprint'], $key, 'Test shipment');
    $id = $submit();
    if ($submit() !== $id || $query->getForGuest($id)['origin'] !== 'guest') {
        throw new RuntimeException('Guest submission or replay failed.');
    }
    $verification->signOut();
    if ($identity->isVerified() || $verification->confirm($mail->lastCode, $token) !== null) {
        throw new RuntimeException('Guest sign-out or one-time verification failed.');
    }
    $om->get(Session::class)->setCustomerId($customerId);
    $mail->lastCode = null;
    $verification->send(null);
    $claim = $identity->pending();
    if (!$claim || !$mail->lastCode || $claim === $token || $verification->confirm($mail->lastCode, $token) !== null
        || $verification->confirm($mail->lastCode, $claim) !== 1
        || $query->getForBuyer($id)['origin'] !== 'guest' || $preference->isEnabled($customerId, $storeId)
    ) {
        throw new RuntimeException('Account claim or opt-out transfer failed.');
    }
} finally {
    $db->rollBack();
}
if ($db->fetchOne($existing) || $db->fetchOne($requests->select(null)->where('r.request_id = ?', $id))
    || $db->fetchOne($db->select()->from($requests->table('quote'), 'entity_id')->where('entity_id = ?', $cart->getId()))
) {
    throw new RuntimeException('Guest fixtures did not roll back.');
}
echo "PASS  Verified guest, submission replay, sign-out, fresh account claim, opt-out and rollback.\n";
