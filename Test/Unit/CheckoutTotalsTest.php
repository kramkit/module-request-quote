<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Checkout\Totals;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Item as QuoteItem;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item as OrderItem;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckoutTotalsTest extends TestCase
{
    private const TOTALS = [
        'subtotal' => '14.5000',
        'shipping' => '3.5000',
        'tax' => '1.2380',
        'grand_total' => '19.2380',
    ];
    private const REQUEST = [
        'store_id' => 3,
        'customer_id' => 10,
        'currency' => 'EUR',
        'subtotal' => '14.5000',
        'items' => [[
            'item_id' => 11, 'product_id' => 22, 'sku' => 'A-22',
            'qty' => '2.0000', 'unit_price' => '7.2500', 'row_total' => '14.5000',
        ]],
    ];
    private const ERROR = 'Magento could not match the agreed prices and totals.';

    public function testCollectsVerifiedTotalsFromTheShippingAddress(): void
    {
        self::assertSame(self::TOTALS, (new Totals())->quote($this->quote(), self::REQUEST));
    }

    public function testCollectsVirtualTotalsFromTheBillingAddress(): void
    {
        $quote = $this->quote(
            virtual: true,
            data: ['grand_total' => '15.7380', 'base_grand_total' => '15.7380'],
            addressData: ['shipping_amount' => 0, 'base_shipping_amount' => 0]
        );

        self::assertSame([
            'subtotal' => '14.5000',
            'shipping' => '0.0000',
            'tax' => '1.2380',
            'grand_total' => '15.7380',
        ], (new Totals())->quote($quote, self::REQUEST));
    }

    #[DataProvider('quoteChanges')]
    public function testRejectsChangesToQuoteIdentityOrTotals(array $overrides): void
    {
        $quote = $this->quote(...$overrides);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(self::ERROR);

        (new Totals())->quote($quote, self::REQUEST);
    }

    public static function quoteChanges(): array
    {
        return [
            'wrong buyer' => [['data' => ['customer_id' => 12]]],
            'currency drift' => [['data' => ['quote_currency_code' => 'USD']]],
            'coupon applied' => [['data' => ['coupon_code' => 'EXAMPLE']]],
            'base subtotal drift' => [['data' => ['base_subtotal' => '14.5001']]],
            'unbalanced grand total' => [['data' => ['grand_total' => '19.2381']]],
            'non-finite grand total' => [['data' => ['grand_total' => INF]]],
            'address discount' => [['addressData' => ['discount_amount' => 1]]],
            'shipping discount' => [['addressData' => ['shipping_discount_amount' => 1]]],
            'base shipping discount' => [['addressData' => ['base_shipping_discount_amount' => 1]]],
            'base shipping amount drift' => [['addressData' => ['base_shipping_amount' => 3.5001]]],
            'base tax amount drift' => [['addressData' => ['base_tax_amount' => 1.2381]]],
            'negative tax with matching totals' => [[
                'data' => ['grand_total' => '16.7620', 'base_grand_total' => '16.7620'],
                'addressData' => ['tax_amount' => -1.238],
            ]],
            'quote line missing' => [['lines' => []]],
        ];
    }

    #[DataProvider('quoteLineChanges')]
    public function testRejectsChangedQuoteLines(array $changes): void
    {
        $quote = $this->quote(lines: [$this->quoteItem($changes)]);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(self::ERROR);

        (new Totals())->quote($quote, self::REQUEST);
    }

    public static function quoteLineChanges(): array
    {
        return [
            'unknown request item' => [['kramkit_rfq_item_id' => 99]],
            'discounts enabled' => [['no_discount' => false]],
            'quantity drift' => [['qty' => 2.0001]],
            'unit price drift' => [['calculation_price' => 7.2501]],
            'base unit price drift' => [['base_calculation_price' => 7.2501]],
            'base row total drift' => [['base_row_total' => '14.5001']],
            'line discount' => [['discount_amount' => 1]],
            'base line discount' => [['base_discount_amount' => 1]],
        ];
    }

    public function testValidatesConvertedOrderWithAnUnpersistedChildItem(): void
    {
        $line = $this->orderItem(['product_type' => 'configurable']);
        $child = $this->orderChild(['parent_item' => $line]);
        self::assertNull($child->getParentItemId());

        (new Totals())->order($this->order(lines: [$line, $child]), $this->quoteWithChild(), $this->review());
    }

    public function testValidatesConvertedOrderWithAPersistedChildItem(): void
    {
        $line = $this->orderItem(['item_id' => 81, 'product_type' => 'configurable']);
        $child = $this->orderChild(['item_id' => 82, 'parent_item_id' => 81]);

        (new Totals())->order($this->order(lines: [$line, $child]), $this->quoteWithChild(), $this->review());
    }

    #[DataProvider('orderChildChanges')]
    public function testRejectsMissingOrChangedOrderChildItems(?array $changes): void
    {
        $line = $this->orderItem(['item_id' => 81, 'product_type' => 'configurable']);
        $lines = [$line];
        if ($changes !== null) {
            $lines[] = $this->orderChild($changes + ['parent_item' => $line]);
        }
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(self::ERROR);

        (new Totals())->order($this->order(lines: $lines), $this->quoteWithChild(), $this->review());
    }

    public static function orderChildChanges(): array
    {
        return [
            'missing child' => [null],
            'unknown child quote item' => [['quote_item_id' => 74]],
            'variant substituted' => [['product_id' => 24, 'sku' => 'A-24']],
            'variant product type changed' => [['product_type' => 'virtual']],
            'quantity not multiplied by parent quantity' => [['qty_ordered' => 1]],
            'base discount on child' => [['base_discount_amount' => 1]],
            'missing parent' => [['parent_item' => null]],
            'conflicting persisted parent' => [['parent_item_id' => 82]],
        ];
    }

    #[DataProvider('orderChanges')]
    public function testRejectsOrderConversionDrift(array $data, string $paymentMethod = 'banktransfer'): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(self::ERROR);

        (new Totals())->order($this->order($data, $paymentMethod), $this->quote(), $this->review());
    }

    public static function orderChanges(): array
    {
        return [
            'different quote' => [['quote_id' => 32]],
            'different shipping method' => [['shipping_method' => 'flatrate_express']],
            'different payment method' => [[], 'checkmo'],
            'different tax amount' => [['tax_amount' => '1.2381']],
            'different base tax amount' => [['base_tax_amount' => '1.2381']],
            'different base subtotal' => [['base_subtotal' => '14.5001']],
            'different base shipping amount' => [['base_shipping_amount' => '3.5001']],
            'different base shipping discount' => [['base_shipping_discount_amount' => '0.0001']],
            'different base grand total' => [['base_grand_total' => '19.2381']],
        ];
    }

    #[DataProvider('orderLineChanges')]
    public function testRejectsMissingOrChangedOrderItems(?array $changes): void
    {
        $order = $this->order(lines: $changes === null ? [] : [$this->orderItem($changes)]);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(self::ERROR);

        (new Totals())->order($order, $this->quote(), $this->review());
    }

    public static function orderLineChanges(): array
    {
        return [
            'line missing' => [null],
            'unknown quote item' => [['quote_item_id' => 72]],
            'SKU changed' => [['sku' => 'A-23']],
            'base price changed' => [['base_price' => '7.2501']],
            'row total changed' => [['row_total' => '14.5001']],
            'base row total changed' => [['base_row_total' => '14.5001']],
        ];
    }

    private function quote(
        bool $virtual = false,
        array $data = [],
        array $addressData = [],
        ?array $lines = null
    ): Quote {
        $address = (new \ReflectionClass(Address::class))->newInstanceWithoutConstructor();
        $address->setData($addressData + [
            'shipping_amount' => 3.5, 'base_shipping_amount' => 3.5,
            'tax_amount' => '1.2380', 'base_tax_amount' => '1.2380',
        ]);
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['isVirtual', 'getAllVisibleItems', 'getAllItems', 'getBillingAddress', 'getShippingAddress'])
            ->getMock();
        $quote->setData($data + [
            'store_id' => 3, 'customer_id' => 10, 'base_currency_code' => 'EUR', 'quote_currency_code' => 'EUR',
            'subtotal' => '14.50', 'base_subtotal' => 14.5, 'grand_total' => 19.238, 'base_grand_total' => '19.2380',
        ]);
        $quote->setId(31);
        $quote->method('isVirtual')->willReturn($virtual);
        $quote->method($virtual ? 'getBillingAddress' : 'getShippingAddress')->willReturn($address);
        $lines ??= [$this->quoteItem()];
        $quote->expects(self::atMost(1))->method('getAllVisibleItems')->willReturn($lines);
        $quote->expects(self::atMost(1))->method('getAllItems')->willReturn($lines);
        return $quote;
    }

    private function quoteWithChild(): Quote
    {
        $child = $this->quoteItem([
            'product_id' => 23, 'sku' => 'A-23', 'qty' => 1, 'parent_item_id' => 71,
        ])->setId(72);
        return $this->quote(lines: [$this->quoteItem(['product_type' => 'configurable']), $child]);
    }

    private function quoteItem(array $changes = []): QuoteItem
    {
        $product = (new \ReflectionClass(Product::class))->newInstanceWithoutConstructor();
        $product->setTypeId($changes['product_type'] ?? 'simple');
        $line = (new \ReflectionClass(QuoteItem::class))->newInstanceWithoutConstructor();
        $line->setData($changes + [
            'kramkit_rfq_item_id' => 11, 'no_discount' => true, 'product' => $product, 'product_id' => 22, 'sku' => 'A-22',
            'qty' => 2, 'calculation_price' => 7.25, 'base_calculation_price' => '7.2500',
            'row_total' => 14.5, 'base_row_total' => '14.50',
        ]);
        return $line->setId(71);
    }

    private function order(array $data = [], string $paymentMethod = 'banktransfer', ?array $lines = null): Order
    {
        $payment = (new \ReflectionClass(Payment::class))->newInstanceWithoutConstructor();
        $payment->setData(['method' => $paymentMethod]);
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()
            ->onlyMethods(['getPayment', 'getItems'])->getMock();
        $order->setData($data + [
            'store_id' => 3, 'customer_id' => 10, 'base_currency_code' => 'EUR', 'order_currency_code' => 'EUR',
            'quote_id' => 31, 'shipping_method' => 'flatrate_flatrate', 'subtotal' => '14.5000',
            'base_subtotal' => '14.5000', 'shipping_amount' => '3.50', 'base_shipping_amount' => '3.50',
            'tax_amount' => 1.238, 'base_tax_amount' => 1.238, 'grand_total' => 19.238, 'base_grand_total' => '19.238',
        ]);
        $order->method('getPayment')->willReturn($payment);
        $order->expects(self::atMost(1))->method('getItems')->willReturn($lines ?? [$this->orderItem()]);
        return $order;
    }

    private function orderItem(array $changes = []): OrderItem
    {
        $line = (new \ReflectionClass(OrderItem::class))->newInstanceWithoutConstructor();
        return $line->setData($changes + [
            'quote_item_id' => 71, 'product_id' => 22, 'product_type' => 'simple', 'sku' => 'A-22',
            'qty_ordered' => '2.0000',
            'price' => 7.25, 'base_price' => '7.2500', 'row_total' => '14.5000', 'base_row_total' => '14.5000',
        ]);
    }

    private function orderChild(array $changes): OrderItem
    {
        return $this->orderItem($changes + ['quote_item_id' => 72, 'product_id' => 23, 'sku' => 'A-23']);
    }

    private function review(): array
    {
        return [
            'request' => self::REQUEST,
            'choices' => ['shipping_method' => 'flatrate_flatrate', 'payment_method' => 'banktransfer'],
            'totals' => self::TOTALS,
        ];
    }
}
