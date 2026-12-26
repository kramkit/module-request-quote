<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Payment\OrderProtection;
use KramKit\RequestQuote\Model\Payment\SettlementScope;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use KramKit\RequestQuote\Plugin\HostedOrderDocumentGuard;
use KramKit\RequestQuote\Plugin\HostedOrderGuard;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\AddressRepository;
use Magento\Sales\Model\Order\Validation\CanInvoice;
use Magento\Sales\Model\Order\Validation\CanShip;
use PHPUnit\Framework\TestCase;

final class HostedOrderGuardTest extends TestCase
{
    public function testUnpaidOrderBlocksAdminActionsAndApiValidation(): void
    {
        $protection = $this->protection(new SettlementScope(), 'open');
        $order = $this->order();
        $actions = new HostedOrderGuard($protection);
        self::assertFalse($actions->afterCanInvoice($order, true));
        self::assertFalse($actions->afterCanShip($order, true));
        self::assertFalse($actions->afterCanCancel($order, true));
        self::assertFalse($actions->afterCanHold($order, true));
        self::assertFalse($actions->afterCanEdit($order, true));
        $documents = new HostedOrderDocumentGuard($protection);
        self::assertCount(1, $documents->afterValidate(new CanInvoice(), [], $order));
        self::assertCount(1, $documents->afterValidate(new CanShip(), [], $order));
    }

    public function testVerifiedInvoiceAllowsNativeShippingStateCheckButNoShipmentWrite(): void
    {
        $scope = new SettlementScope();
        $protection = $this->protection($scope, 'open');
        $order = $this->order(state: Order::STATE_PROCESSING, paid: '35.0000');
        $actions = new HostedOrderGuard($protection);
        $scope->during(44, 'invoice', function () use ($protection, $order, $actions): void {
            self::assertTrue($actions->afterCanInvoice($order, true));
            self::assertTrue($actions->afterCanShip($order, true));
            self::assertFalse($actions->afterCanCancel($order, true));
            self::assertFalse($actions->afterCanInvoice($this->order(id: 45), true));
            $protection->assertCanSave($order);
            $documents = new HostedOrderDocumentGuard($protection);
            self::assertCount(1, $documents->afterValidate(new CanShip(), [], $order));
            $this->expectException(LocalizedException::class);
            $protection->assertDocumentWrite('ship', 44, 0, 0);
        });
    }

    public function testExpiredSessionAllowsOnlyScopedCancellation(): void
    {
        $scope = new SettlementScope();
        $protection = $this->protection($scope, 'open');
        $actions = new HostedOrderGuard($protection);
        $order = $this->order(state: Order::STATE_CANCELED);
        $scope->during(44, 'cancel', function () use ($actions, $protection, $order): void {
            self::assertTrue($actions->afterCanCancel($order, true));
            self::assertFalse($actions->afterCanInvoice($order, true));
            self::assertFalse($actions->afterCanHold($order, true));
            $protection->assertCanSave($order);
        });
        self::assertFalse($actions->afterCanCancel($order, true));
    }

    public function testScopeClearsAfterException(): void
    {
        $scope = new SettlementScope();
        try {
            $scope->during(44, 'invoice', static function (): void {
                throw new \RuntimeException('Aborted');
            });
            self::fail('Expected the original exception to propagate.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Aborted', $exception->getMessage());
        }
        self::assertFalse($scope->allows(44, 'invoice'));
    }

    public function testApiOrderUpdateCannotOmitItsRfqFieldToBypassProtection(): void
    {
        $protection = $this->protection(new SettlementScope(), 'review');
        $this->expectException(LocalizedException::class);
        $protection->assertCanSave($this->order(rfqId: null));
    }

    public function testApiAddressUpdateCannotOmitItsOrderReference(): void
    {
        $protection = $this->protection(new SettlementScope(), 44, 'checking');
        $address = $this->createStub(OrderAddressInterface::class);
        $address->method('getEntityId')->willReturn(17);
        $plugin = new HostedOrderDocumentGuard($protection);
        $this->expectException(LocalizedException::class);
        $plugin->beforeSave($this->createStub(AddressRepository::class), $address);
    }

    public function testNewOrdersAndLoadedOrdinaryOrdersDoNotReadPaymentTable(): void
    {
        $requests = $this->createMock(Requests::class);
        $requests->expects($this->never())->method('connection');
        $protection = new OrderProtection($requests, new SettlementScope());
        $protection->assertCanSave($this->order(id: 0));
        $ordinary = $this->order(rfqId: null, original: ['entity_id' => 44, 'kramkit_rfq_id' => null]);
        $protection->assertCanSave($ordinary);
        self::assertTrue((new HostedOrderGuard($protection))->afterCanShip($ordinary, true));
    }

    public function testPaidOrderKeepsNativeWorkflow(): void
    {
        $protection = $this->protection(new SettlementScope(), 'paid');
        $order = $this->order(state: Order::STATE_PROCESSING, paid: '35.0000');
        $protection->assertCanSave($order);
        $protection->assertDocumentWrite('ship', 44, 0, 0);
        self::assertTrue((new HostedOrderGuard($protection))->afterCanShip($order, true));
    }

    private function order(
        int $id = 44,
        ?int $rfqId = 5,
        string $state = Order::STATE_PENDING_PAYMENT,
        string $paid = '0.0000',
        array $original = []
    ): Order {
        $order = $this->createStub(Order::class);
        $order->method('getId')->willReturn($id);
        $order->method('getData')->willReturnCallback(static fn (string $key): ?int => $key === 'kramkit_rfq_id' ? $rfqId : null);
        $order->method('getOrigData')->willReturnCallback(static fn (string $key): mixed => $original[$key] ?? null);
        $order->method('getState')->willReturn($state);
        $order->method('getTotalPaid')->willReturn($paid);
        $order->method('getGrandTotal')->willReturn('35.0000');
        return $order;
    }

    private function protection(SettlementScope $scope, string|int|false ...$results): OrderProtection
    {
        $db = $this->createStub(AdapterInterface::class);
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $db->method('select')->willReturn($select);
        $db->method('fetchOne')->willReturnCallback(static function () use (&$results): string|int|false {
            $result = $results[0];
            if (count($results) > 1) {
                array_shift($results);
            }
            return $result;
        });
        $requests = $this->createStub(Requests::class);
        $requests->method('connection')->willReturn($db);
        $requests->method('table')->willReturnArgument(0);
        return new OrderProtection($requests, $scope);
    }
}
