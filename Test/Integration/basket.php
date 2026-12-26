<?php
declare(strict_types=1);

use KramKit\RequestQuote\Model\Basket\Basket;
use KramKit\RequestQuote\Model\Query;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || $argc !== 5 || !getenv('RFQ_TEST_DB') || (int)$argv[2] < 1
    || !str_ends_with($argv[3], '@example.test') || !preg_match('/^[a-z0-9_.-]+$/iD', $argv[4])
) {
    fwrite(STDERR, "Set RFQ_TEST_DB and supply a test root, store ID, synthetic buyer email and simple SKU.\n");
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

$stores = $om->get(StoreManagerInterface::class);
$stores->setCurrentStore((int)$argv[2]);
$buyer = $om->get(CustomerRepositoryInterface::class)->get($argv[3], (int)$stores->getStore()->getWebsiteId());
$om->get(Session::class)->setCustomerId((int)$buyer->getId());
$basket = $om->get(Basket::class);
$before = $basket->view();
if ($before['items'] || $before['message'] !== '') {
    throw new RuntimeException('Use a synthetic account with an empty quote list.');
}
$check = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException($label);
    }
    echo "PASS  $label\n";
};

$db->beginTransaction();
try {
    $sku = $argv[4];
    $basket->edit('import', $before['revision'], ['text' => "$sku,2,10\n$sku\t1\t10"]);
    $list = $basket->view();
    $line = $list['items'][0];
    $check(count($list['items']) === 1 && $line['qty'] === '3.0000', 'Combine CSV and tab-separated quantities');
    $check($line['target_price'] === '10.0000' && !isset($line['selection']), 'Target and public list fields');
    $note = 'Sample lot · Zürich';
    $post = ['message' => 'Test lot', 'lines' => [$line['key'] => [
        'qty' => '3', 'target_price' => '9.95', 'buyer_note' => $note, 'unit_price' => '0.01',
    ]]];
    $token = bin2hex(random_bytes(16));
    $send = static fn(): int => $basket->send($list['revision'], $list['fingerprint'], $token, $post);
    $id = $send();
    $check($basket->view()['items'] === [], 'Successful submission clears the list');
    $row = $om->get(Query::class)->getForBuyer($id);
    $item = $row['items'][0];
    $check($row['origin'] === 'list' && $item['sku'] === $sku && $item['buyer_note'] === $note, 'Line snapshot');
    $check($item['target_price'] === '9.9500' && $item['unit_price'] === null, 'A target cannot set a seller price');
    $check(!isset($item['selection']) && !isset($row['owner_id']), 'Only buyer-visible data');
    $basket->edit('repeat', -1, ['id' => $id]);
    $repeated = $basket->view();
    $check(
        $repeated['items'][0]['buyer_note'] === $note && $repeated['items'][0]['target_price'] === '9.9500',
        'Repeat keeps the buyer terms'
    );
    $check($send() === $id && $basket->view() === $repeated, 'A retry cannot consume the next list');
    try {
        $basket->edit('update', $list['revision'], $post);
        throw new RuntimeException('Stale edit accepted.');
    } catch (LocalizedException) {
        $check($basket->view() === $repeated, 'Stale edit leaves the list unchanged');
    }
} finally {
    $db->rollBack();
}
$check($basket->view() === $before && !$db->fetchOne(
    $db->select()->from($requests->table('kramkit_rfq'), 'request_id')->where('request_id = ?', $id)
), 'List and request rolled back');
