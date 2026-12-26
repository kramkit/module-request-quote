<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Api\EventFeed;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EventFeedTest extends TestCase
{
    private const FROM = 1700000000;
    private const END = self::FROM + 600;
    private const AFTER = '2-1700000000-1700000600-1700000020-5-3';

    #[DataProvider('denied')]
    public function testAccessRequiresAllGates(array $settings): void
    {
        $this->expectException(AuthorizationException::class);
        $this->feed($settings)->getEvents(self::FROM, self::END);
    }

    public static function denied(): iterable
    {
        yield 'anonymous' => [['type' => UserContextInterface::USER_TYPE_GUEST]];
        yield 'customer' => [['type' => UserContextInterface::USER_TYPE_CUSTOMER]];
        yield 'unidentified' => [['user' => 0]];
        yield 'no permission' => [['allowed' => false]];
        yield 'store disabled' => [['active' => false]];
        yield 'admin scope' => [['store' => 0]];
        yield 'quotes disabled' => [['quotes' => false]];
        yield 'export disabled' => [['export' => false]];
    }

    #[DataProvider('invalidPage')]
    public function testBounds(int $from, int $until, string $cursor, int $size): void
    {
        $this->expectException(InputException::class);
        $this->feed()->getEvents($from, $until, $cursor, $size);
    }

    public static function invalidPage(): iterable
    {
        yield 'reversed' => [self::END, self::FROM, '', 20];
        yield 'future' => [time() - 60, time() + 3600, '', 20];
        yield 'too long' => [self::FROM, self::FROM + 31 * 86400 + 1, '', 20];
        yield 'too many' => [self::FROM, self::END, '', 201];
        yield 'zero limit' => [self::FROM, self::END, '', 0];
        yield 'bad cursor' => [self::FROM, self::END, 'invalid', 10];
        yield 'other store' => [self::FROM, self::END, '3' . substr(self::AFTER, 1), 10];
        yield 'new window' => [self::FROM + 1, self::END, self::AFTER, 10];
        yield 'position before start' => [self::FROM, self::END, '2-1700000000-1700000600-1699999999-5-3', 10];
    }

    public function testLookaheadPreservesExactBoundaryAndRestrictsOrderFieldsToOrderEvents(): void
    {
        $base = [
            'store_id' => '2', 'request_id' => '5', 'created_at' => gmdate('Y-m-d H:i:s', self::FROM + 20),
            'order_id' => 101, 'order_increment_id' => '000000101', 'order_version' => '3',
            'ordered_amount' => '146.0000', 'currency' => 'EUR', 'actor_type' => 'buyer',
            'expires_at' => null, 'subtotal' => null,
        ];
        $order = ['version' => '4', 'action' => 'order'] + $base;
        $page = $this->feed([], [['version' => '3', 'action' => 'accept'] + $base, $order])
            ->getEvents(self::FROM, self::END, '', 1);
        self::assertCount(1, $page->getItems());
        self::assertSame(self::AFTER, $page->getNextAfter());
        self::assertSame('2-5-3', $page->getItems()[0]->getEventId());
        self::assertNull($page->getItems()[0]->getOrderId());
        self::assertNull($page->getItems()[0]->getAcceptedVersion());
        self::assertNull($page->getItems()[0]->getSubtotal());
        $page = $this->feed(['type' => UserContextInterface::USER_TYPE_ADMIN], [$order])
            ->getEvents(self::FROM, self::END, self::AFTER, 1);
        self::assertNull($page->getNextAfter());
        $event = $page->getItems()[0];
        self::assertSame('2-5-4', $event->getEventId());
        self::assertSame(3, $event->getAcceptedVersion());
        self::assertSame(101, $event->getOrderId());
        self::assertSame('000000101', $event->getOrderIncrementId());
        self::assertSame('146.0000', $event->getSubtotal());
    }

    private function feed(array $options = [], array $rows = []): EventFeed
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn($options['store'] ?? 2);
        $store->method('getIsActive')->willReturn($options['active'] ?? true);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $users = $this->createStub(UserContextInterface::class);
        $users->method('getUserType')->willReturn($options['type'] ?? UserContextInterface::USER_TYPE_INTEGRATION);
        $users->method('getUserId')->willReturn($options['user'] ?? 8);
        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturn($options['quotes'] ?? true);
        $settings = $this->createStub(ScopeConfigInterface::class);
        $settings->method('isSetFlag')->willReturn($options['export'] ?? true);
        $acl = $this->createStub(AuthorizationInterface::class);
        $acl->method('isAllowed')->willReturn($options['allowed'] ?? true);
        $select = $this->createStub(Select::class);
        foreach (['from', 'joinInner', 'where', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $db = $this->createStub(AdapterInterface::class);
        $db->method('select')->willReturn($select);
        $db->method('fetchAll')->willReturn($rows);
        $requests = $this->createStub(Requests::class);
        $requests->method('table')->willReturnArgument(0);
        $requests->method('connection')->willReturn($db);
        return new EventFeed($requests, $config, $settings, $stores, $users, $acl);
    }
}
