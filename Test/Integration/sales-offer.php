<?php
declare(strict_types=1);

use KramKit\RequestQuote\Model\Admin\SalesOffer;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Query;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\User\Model\User;

if (PHP_SAPI !== 'cli' || $argc !== 7 || getenv('RFQ_SALES_TEST') !== '1' || !getenv('RFQ_TEST_DB')
    || !preg_match('/^[1-9][0-9]{0,4}$/D', $argv[2]) || !str_ends_with($argv[3], '@example.test')
    || !preg_match('/^[a-z0-9_.-]+$/iD', $argv[4]) || !preg_match('/^[0-9]{1,8}(\.[0-9]{1,2})?$/D', $argv[5])
    || !preg_match('/^[a-z0-9_.-]+$/iD', $argv[6])
) {
    fwrite(STDERR, "Use a disposable root, store ID, test buyer email, simple SKU, unit price and test administrator.\n");
    exit(1);
}
require rtrim($argv[1], '/') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$om->configure($om->get(ConfigLoaderInterface::class)->load('adminhtml'));
$requests = $om->get(Requests::class);
$db = $requests->connection();
$storeId = (int)$argv[2];
if ($db->fetchOne('SELECT DATABASE()') !== getenv('RFQ_TEST_DB')
    || !$om->get(Config::class)->salesEnabled($storeId) || $db->getTransactionLevel()
) {
    throw new RuntimeException('Select the disposable database and enable sales offers for this store view.');
}
$seller = $om->create(User::class)->loadByUsername($argv[6]);
if (!$seller->getId() || !$seller->getIsActive() || !str_ends_with((string)$seller->getEmail(), '@example.test')) {
    throw new RuntimeException('Use an active test administrator with an example.test email address.');
}
$om->get(Session::class)->setUser($seller);
$stores = $om->get(StoreManagerInterface::class);
$stores->setCurrentStore(0);
$sales = $om->get(SalesOffer::class);
$fields = [
    'email' => $argv[3], 'store_id' => $argv[2], 'days' => '7',
    'lines' => $argv[4] . ',2,' . $argv[5], 'message' => 'Delivery to Zürich',
];
$token = bin2hex(random_bytes(16));
$table = $requests->table('kramkit_rfq');
$count = static fn(): int => (int)$db->fetchOne(
    $db->select()->from($table, new Zend_Db_Expr('COUNT(*)'))->where('submission_key = ?', $token)
);
$db->beginTransaction();
try {
    $preview = $sales->preview($fields);
    if ($count() || (int)$stores->getStore()->getId() !== 0) {
        throw new RuntimeException('Preview wrote a request or leaked store scope.');
    }
    $id = $sales->publish($fields, $preview, $token);
    if ($sales->publish($fields, $preview, $token) !== $id || $count() !== 1 || (int)$stores->getStore()->getId() !== 0) {
        throw new RuntimeException('A retry changed the request or store scope.');
    }
    $request = $om->get(Query::class)->getForAdmin($id);
    $event = $request['history'][0];
    $item = $request['items'][0];
    if ($request['origin'] !== 'sales' || $request['status'] !== 'offered' || (int)$request['version'] !== 1
        || (int)$request['owner_id'] !== (int)$seller->getId()
        || count($request['history']) !== 1 || $event['action'] !== 'offer' || $event['actor_type'] !== 'seller'
        || $event['message'] !== $fields['message'] || $request['subtotal'] !== bcmul($argv[5], '2', 4)
        || $item['unit_price'] !== bcadd($argv[5], '0', 4) || $item['target_price'] !== null || $request['order_id']
    ) {
        throw new RuntimeException('Initial seller event, amounts or order state are incorrect.');
    }
    echo "PASS  One reviewed sales offer, correct prices, owner, seller history, isolated scope and safe replay.\n";
} finally {
    $db->rollBack();
}
if ($count() !== 0) {
    throw new RuntimeException('Sales test request survived rollback.');
}
echo "PASS  Sales offer fixture rolled back.\n";
