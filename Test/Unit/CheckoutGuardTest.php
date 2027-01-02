<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Checkout\Inventory;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Plugin\CheckoutInventory;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Quote\Model\Quote;
use Magento\Framework\DataObject;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

final class CheckoutGuardTest extends TestCase
{
    private function guard(Inventory $inventory, CartRepositoryInterface $carts, bool $enabled): CheckoutInventory
    {
        $config = $this->createStub(Config::class);
        $config->method('checkoutEnabled')->willReturnCallback(static fn(int $id) => $enabled && $id === 3);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([new DataObject(['id' => 2]), new DataObject(['id' => 3])]);
        return new CheckoutInventory($inventory, $carts, $config, $stores);
    }

    public function testDisabledQuoteCheckoutDoesNotLoadTheCart(): void
    {
        $inventory = $this->createMock(Inventory::class);
        $inventory->method('requiresCheckoutGuard')->willReturn(true);
        $inventory->expects(self::never())->method('synchronize');
        $carts = $this->createMock(CartRepositoryInterface::class);
        $carts->expects(self::never())->method('getActive');
        self::assertSame(45, $this->guard($inventory, $carts, false)->aroundPlaceOrder(
            $this->createStub(CartManagementInterface::class),
            static fn() => 45,
            7
        ));
    }

    public function testNativeCheckoutKeepsItsOwnGuardAndReceivesTheOriginalPayment(): void
    {
        $inventory = $this->createMock(Inventory::class);
        $inventory->method('requiresCheckoutGuard')->willReturn(false);
        $inventory->expects(self::never())->method('synchronize');
        $carts = $this->createMock(CartRepositoryInterface::class);
        $carts->expects(self::never())->method('getActive');
        $payment = $this->createStub(PaymentInterface::class);
        $plugin = $this->guard($inventory, $carts, true);
        self::assertSame([7, $payment], $plugin->aroundPlaceOrder(
            $this->createStub(CartManagementInterface::class),
            static fn(...$args) => $args,
            7,
            $payment
        ));
    }

    public function testLegacyCheckoutIncludesChildItemsAndPreservesTheOrderId(): void
    {
        $inventory = $this->createMock(Inventory::class);
        $inventory->method('requiresCheckoutGuard')->willReturn(true);
        $inventory->expects(self::once())->method('synchronize')->with(2, [61, 83], self::isCallable())
            ->willReturnCallback(static fn(int $store, array $ids, callable $place) => $place());
        $carts = $this->createMock(CartRepositoryInterface::class);
        $cart = $this->createStub(Quote::class);
        $cart->method('getStoreId')->willReturn(2);
        $items = [];
        foreach ([61, 83] as $id) {
            $items[] = new DataObject(['product_id' => $id]);
        }
        $cart->method('getAllItems')->willReturn($items);
        $carts->expects(self::once())->method('getActive')->with(7)->willReturn($cart);
        self::assertSame(119, ($this->guard($inventory, $carts, true))->aroundPlaceOrder(
            $this->createStub(CartManagementInterface::class),
            static fn($id, $payment) => $id === 7 && $payment === null ? 119 : 0,
            7
        ));
    }
}
