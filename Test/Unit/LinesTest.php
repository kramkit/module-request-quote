<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Checkout\Lines;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Option as ProductOption;
use Magento\CatalogInventory\Api\StockStateInterface;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Store\Model\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class LinesTest extends TestCase
{
    public function testRebuildsConfigurableVariantAndPricesOnlyItsVisibleLine(): void
    {
        $type = $this->createStub(Configurable::class);
        $product = $this->product(15, 'configurable', 'A', 4, $type);
        $variant = $this->product(16, 'simple', 'A-1', 1);
        $type->method('getConfigurableAttributes')->willReturn([new DataObject(['attribute_id' => 19])]);
        $type->method('getProductByAttributes')->willReturn($variant);

        $child = $this->item($variant, 'A-1', 1.0);
        $line = $this->item($product, 'A-1', 2.0, [
            'attributes' => '{"19":"26"}', 'simple_product' => '16', 'product_qty_16' => '1',
        ]);
        $child->setParentItem($line);

        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::exactly(2))->method('getById')
            ->willReturnMap([[15, false, 2, true, $product], [16, false, 2, true, $variant]]);
        $stock = $this->createMock(StockStateInterface::class);
        $stock->expects(self::once())->method('checkQuoteItemQty')->with(16, 2.0, 2.0, 0.0, 3)
            ->willReturn(new DataObject(['has_error' => false]));
        $quote = $this->quote([$line], [$line, $child]);
        $quote->expects(self::once())->method('addProduct')->willReturnCallback(
            static function (Product $candidate, DataObject $request) use ($line): Item {
                self::assertSame(15, $candidate->getId());
                self::assertSame(['qty' => 2.0, 'super_attribute' => [19 => 26]], $request->getData());
                return $line;
            }
        );
        $row = $this->row(11, 15, 'A-1', '2.0000', [
            'type' => 'configurable', 'virtual' => false, 'child' => ['id' => 16, 'sku' => 'A-1', 'type' => 'simple'],
            'super_attribute' => [19 => 26], 'options' => [],
        ]);

        (new Lines($products, $stock))->add($quote, [$row]);

        self::assertSame(18.25, $line->getCustomPrice());
        self::assertSame(18.25, $line->getOriginalCustomPrice());
        self::assertSame(11, $line->getData('kramkit_rfq_item_id'));
        self::assertTrue($line->getNoDiscount());
        self::assertTrue($child->getNoDiscount());
        self::assertNull($child->getData('kramkit_rfq_item_id'));
        self::assertNull($child->getCustomPrice());
    }

    public function testUsesCumulativeStockForIndependentlyConfiguredLines(): void
    {
        $product = $this->product(15, 'simple', 'A');
        $first = $this->item($product, 'A', 2.0, ['option_ids' => '3', 'option_3' => 'Alpha']);
        $second = $this->item($product, 'A', 3.0, ['option_ids' => '3', 'option_3' => 'Bêta']);
        $quote = $this->quote([$first, $second]);
        $quote->expects(self::once())->method('addProduct')->willReturn($first);
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('getById')->willReturn($product);
        $stock = $this->createMock(StockStateInterface::class);
        $expected = [[15, 2.0, 2.0, 0.0, 3], [15, 3.0, 5.0, 0.0, 3]];
        $stock->expects(self::exactly(2))->method('checkQuoteItemQty')->willReturnCallback(
            static function (...$arguments) use (&$expected): DataObject {
                self::assertSame(array_shift($expected), $arguments);
                return new DataObject(['has_error' => !$expected]);
            }
        );
        $selection = ['type' => 'simple', 'virtual' => false, 'child' => null, 'super_attribute' => [], 'options' => []];
        $selection['options'][3] = ['type' => 'field', 'value' => 'Alpha'];
        $row1 = $this->row(11, 15, 'A', '2.0000', $selection);
        $selection['options'][3]['value'] = 'Bêta';
        $row2 = $this->row(12, 15, 'A', '3.0000', $selection);

        $this->expectExceptionMessage('The quoted quantity for item A is unavailable.');
        (new Lines($products, $stock))->add($quote, [$row1, $row2]);
    }

    #[DataProvider('changedItems')]
    public function testRejectsNativeQuoteThatWouldChangeTheAcceptedItems(float $qty, string $sku, bool $merged): void
    {
        $product = $this->product(15, 'simple', 'A');
        $line = $this->item($product, $sku, $qty);
        $quote = $this->quote([$line]);
        $quote->expects(self::exactly($merged ? 2 : 1))->method('addProduct')->willReturn($line);
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('getById')->willReturn($product);
        $stock = $this->createStub(StockStateInterface::class);
        $stock->method('checkQuoteItemQty')->willReturn(new DataObject(['has_error' => false]));
        $rows = [$this->row(11, 15, 'A', '2.0000')];
        if ($merged) {
            $rows[] = $this->row(12, 15, 'A', '2.0000');
        }

        $this->expectException(LocalizedException::class);
        (new Lines($products, $stock))->add($quote, $rows);
    }

    public static function changedItems(): array
    {
        return [
            'changed quantity' => [2.0001, 'A', false],
            'changed SKU' => [2.0, 'other', false],
            'merged item' => [2.0, 'A', true],
        ];
    }

    public function testRejectsHiddenStandaloneProductPriorToAddingIt(): void
    {
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('getById')->willReturn($this->product(15, 'simple', 'A', 1));
        $quote = $this->quote([]);
        $quote->expects(self::never())->method('addProduct');
        $stock = $this->createMock(StockStateInterface::class);
        $stock->expects(self::never())->method('checkQuoteItemQty');

        $this->expectException(LocalizedException::class);
        (new Lines($products, $stock))->add($quote, [$this->row(11, 15, 'A', '2.0000')]);
    }

    private function row(int $id, int $productId, string $sku, string $qty, ?array $selection = null): array
    {
        return ['item_id' => $id, 'product_id' => $productId, 'sku' => $sku, 'name' => 'Example',
            'qty' => $qty, 'unit_price' => '18.2500', 'options' => '',
            'selection' => $selection === null ? null : json_encode($selection, JSON_THROW_ON_ERROR)];
    }

    private function product(
        int $id,
        string $type,
        string $sku,
        int $visibility = 4,
        ?Configurable $typeInstance = null
    ): Product {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getTypeId')->willReturn($type);
        $product->method('getSku')->willReturn($sku);
        $product->method('getStoreId')->willReturn(2);
        $product->method('getWebsiteIds')->willReturn([3]);
        $product->method('getStatus')->willReturn(1);
        $product->method('getVisibility')->willReturn($visibility);
        $product->method('isSalable')->willReturn(true);
        $product->method('getTypeInstance')->willReturn($typeInstance);
        $option = $this->createStub(ProductOption::class);
        $option->method('getType')->willReturn('field');
        $product->method('getOptionById')->willReturnMap([[3, $option]]);
        return $product;
    }

    private function item(Product $product, string $sku, float $qty, array $optionValues = []): Item
    {
        $options = [];
        foreach ($optionValues as $code => $value) {
            $options[$code] = new DataObject(['value' => $value]);
        }
        return new class ($product, $sku, $qty, $options) extends Item {
            public function __construct(
                private readonly Product $fixtureProduct,
                string $sku,
                float $qty,
                private readonly array $fixtureOptions
            ) {
                $this->setData(['product_id' => $fixtureProduct->getId(), 'sku' => $sku, 'qty' => $qty]);
            }

            public function getProduct(): Product
            {
                return $this->fixtureProduct;
            }

            public function getOptionByCode($code): ?DataObject
            {
                return $this->fixtureOptions[$code] ?? null;
            }

            public function getOptionsByCode(): array
            {
                return $this->fixtureOptions;
            }
        };
    }

    private function quote(array $visible, ?array $all = null): Quote&MockObject
    {
        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn(3);
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods([
                'getStore', 'getItemsCollection', 'getAllItems', 'getAllVisibleItems', 'getCustomerGroupId', 'addProduct', 'save',
            ])
            ->getMock();
        $quote->setData(['store_id' => 2, 'customer_id' => 10]);
        $quote->method('getStore')->willReturn($store);
        $quote->method('getCustomerGroupId')->willReturn(1);
        $quote->method('getItemsCollection')->willReturnOnConsecutiveCalls([], $all ?? $visible);
        $quote->method('getAllItems')->willReturn($all ?? $visible);
        $quote->method('getAllVisibleItems')->willReturn($visible);
        $quote->expects(self::never())->method('save');
        return $quote;
    }
}
