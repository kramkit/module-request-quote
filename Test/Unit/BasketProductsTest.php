<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Basket\Eligibility;
use KramKit\RequestQuote\Model\Basket\Import;
use KramKit\RequestQuote\Model\Basket\Products;
use KramKit\RequestQuote\Model\CartSnapshot;
use KramKit\RequestQuote\Model\Checkout\Lines;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Option;
use Magento\Catalog\Model\Product\Type\Simple;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class BasketProductsTest extends TestCase
{
    private const SELECTION = '{"type":"simple","virtual":false,"child":null,"super_attribute":[],"options":[]}';

    public function testPdpPassesOnlyNativeSelectionsToANewInactiveQuote(): void
    {
        $option = $this->createStub(Option::class);
        $option->method('getType')->willReturn('field');
        $product = $this->product(['options' => [7 => $option]]);
        $line = $this->createStub(Item::class);
        $line->method('__call')->willReturnCallback(static fn(string $method) => $method === 'getProductId' ? 15 : null);
        $quote = $this->quote([$line]);
        $quote->expects(self::once())->method('addProduct')->willReturnCallback(
            static function (Product $candidate, DataObject $request) use ($line, $product, $quote): Item {
                self::assertNotSame($product, $candidate);
                self::assertNull($quote->getId());
                self::assertFalse($quote->getIsActive());
                self::assertSame(113, $quote->getCustomerId());
                self::assertSame([
                    'qty' => 2.75,
                    'options' => [7 => 'Jade & André'],
                    'super_attribute' => [],
                ], $request->getData());
                return $line;
            }
        );
        $snapshot = $this->createMock(CartSnapshot::class);
        $snapshot->expects(self::once())->method('line')->with($line, false)
            ->willReturn($this->line('2.7500', 'Engraving: Jade & André'));
        $products = $this->service($product, $quote, $snapshot);

        $result = $products->fromProduct(15, [
            'product' => '15', 'qty' => '2,75', 'options' => [7 => 'Jade & André'],
            'form_key' => 'key', 'list_action' => 'add_product', 'related_product' => '71',
            'custom_price' => '0.01', 'customer_id' => 77, 'store_id' => 9, 'reset_count' => 1,
        ]);
        self::assertSame(
            $this->line('2.7500', 'Engraving: Jade & André') + ['target_price' => null, 'buyer_note' => ''],
            $result
        );
    }

    #[DataProvider('unavailableProducts')]
    public function testRejectsProductsOutsideTheCatalogBoundary(array $overrides, array $params): void
    {
        if (!empty($overrides['file'])) {
            $option = $this->createStub(Option::class);
            $option->method('getType')->willReturn('file');
            $overrides['options'] = [7 => $option];
        }
        $quote = $this->quote();
        $quote->expects(self::never())->method('addProduct');
        $this->expectException(LocalizedException::class);
        $this->service($this->product($overrides), $quote)->fromProduct(15, $params);
    }

    public static function unavailableProducts(): array
    {
        return [
            'hidden' => [['visibility' => 1], []],
            'disabled' => [['status' => 2], []],
            'other website' => [['websites' => [4]], []],
            'not salable' => [['salable' => false], []],
            'unsupported type' => [['type' => 'bundle'], []],
            'file option' => [['file' => true], []],
            'file parameter' => [[], ['options_999_file_action' => 'save_old']],
            'malformed quantity' => [[], ['qty' => ['1']]],
            'unknown option' => [[], ['options' => [999 => 'unknown']]],
            'unknown attribute' => [[], ['super_attribute' => [99 => 13]]],
        ];
    }

    public function testImportResolvesSkusInOneLookupAndReportsTheFailingRow(): void
    {
        $resource = $this->createMock(ProductResource::class);
        $resource->expects(self::once())->method('getProductsIdsBySkus')->with(['sku-a', 'UNKNOWN'])
            ->willReturn(['SKU-A' => 15]);
        $product = $this->product();
        $line = $this->item($product);
        $quote = $this->quote([$line]);
        $quote->expects(self::once())->method('addProduct')->willReturn($line);
        $this->expectExceptionMessage('Row 3 (UNKNOWN). This product is unknown or unavailable');

        $this->service($product, $quote, resource: $resource)->fromText("sku-a,1,5\n\nUNKNOWN,1");
    }

    public function testImportTellsTheBuyerToConfigureAProductOnItsPage(): void
    {
        $resource = $this->createStub(ProductResource::class);
        $resource->method('getProductsIdsBySkus')->willReturn(['SKU-A' => 15]);
        $quote = $this->quote();
        $quote->expects(self::never())->method('addProduct');
        $this->expectExceptionMessage('Row 1 (SKU-A). Open the product page to choose its options');

        $this->service($this->product(['required' => true]), $quote, resource: $resource)->fromText('SKU-A');
    }

    public function testImportCapturesStandaloneProductAndKeepsTargetPriceSeparate(): void
    {
        $resource = $this->createStub(ProductResource::class);
        $resource->method('getProductsIdsBySkus')->willReturn(['SKU-A' => 15]);
        $product = $this->product();
        $line = $this->item($product);
        $quote = $this->quote([$line]);
        $quote->expects(self::once())->method('addProduct')->willReturnCallback(
            static function (Product $candidate, DataObject $request) use ($line): Item {
                self::assertSame(15, $candidate->getId());
                self::assertSame(['qty' => 1.0, 'options' => [], 'super_attribute' => []], $request->getData());
                return $line;
            }
        );
        self::assertSame(
            [$this->line() + ['target_price' => '5.2500', 'buyer_note' => '']],
            $this->service($product, $quote, resource: $resource)->fromText('SKU-A,,5.25')
        );
    }

    public function testRejectsAFileOptionOnTheSelectedVariantBeforeNativePreparation(): void
    {
        $file = $this->createStub(Option::class);
        $file->method('getType')->willReturn('file');
        $variant = $this->product(['id' => 16, 'visibility' => 1, 'options' => [7 => $file]]);
        $type = $this->createMock(Configurable::class);
        $type->method('getConfigurableAttributes')->willReturn([new DataObject(['attribute_id' => 19])]);
        $type->expects(self::once())->method('getProductByAttributes')->with([19 => '26'])->willReturn($variant);
        $product = $this->product(['type' => 'configurable', 'type_instance' => $type]);
        $quote = $this->quote();
        $quote->expects(self::never())->method('addProduct');
        $this->expectExceptionMessage('Products with file upload options');

        $this->service($product, $quote)->fromProduct(15, ['super_attribute' => [19 => '26']]);
    }

    public function testConfigurableSelectionUsesAttributesToResolveTheHiddenChild(): void
    {
        $variant = $this->product(['id' => 16, 'visibility' => 1]);
        $type = $this->createMock(Configurable::class);
        $type->method('getConfigurableAttributes')->willReturn([new DataObject(['attribute_id' => 19])]);
        $type->expects(self::once())->method('getProductByAttributes')->with([19 => '26'])->willReturn($variant);
        $product = $this->product(['type' => 'configurable', 'type_instance' => $type]);
        $line = $this->item($product, ['product_type' => 'configurable']);
        $line->addChild($this->item($variant, ['product_id' => 16]));
        $quote = $this->quote([$line]);
        $quote->expects(self::once())->method('addProduct')->willReturnCallback(
            static function (Product $candidate, DataObject $request) use ($line): Item {
                self::assertSame(15, $candidate->getId());
                self::assertSame(['qty' => 1.0, 'options' => [], 'super_attribute' => [19 => '26']], $request->getData());
                return $line;
            }
        );
        $result = array_replace($this->line('1.0000', 'Size: Large'), [
            'selection' => '{"type":"configurable","virtual":false,"child":{"id":16,"sku":"SKU-A","type":"simple"},'
                . '"super_attribute":{"19":26},"options":[]}',
        ]);
        $snapshot = $this->createMock(CartSnapshot::class);
        $snapshot->expects(self::once())->method('line')->with($line, false)->willReturn($result);
        self::assertSame(
            $result + ['target_price' => null, 'buyer_note' => ''],
            $this->service($product, $quote, $snapshot)
                ->fromProduct(15, ['super_attribute' => [19 => '26'], 'selected_configurable_option' => '999'])
        );
    }

    public function testValidationAcceptsLegacyOptionlessSelectionsAndUsesOnlyServerSideInputsForReconstruction(): void
    {
        $product = $this->product();
        $line = $this->item($product, ['kramkit_rfq_item_id' => 1]);
        $quote = $this->quote([$line]);
        $input = array_replace($this->line(), [
            'selection' => null, 'item_id' => 42, 'unit_price' => '0.0001', 'target_price' => '3.0000',
        ]);
        $lines = $this->createMock(Lines::class);
        $lines->expects(self::once())->method('add')
            ->with($quote, [array_replace($input, ['item_id' => 1, 'unit_price' => '1.0000'])]);
        $quote->expects(self::never())->method('addProduct');

        $this->service($product, $quote, lines: $lines)->validate([$input]);
    }

    public function testValidationRejectsChangedProductDetails(): void
    {
        $product = $this->product();
        $line = $this->item($product, ['name' => 'Changed name', 'kramkit_rfq_item_id' => 1]);
        $quote = $this->quote([$line]);
        $quote->expects(self::never())->method('addProduct');
        $this->expectExceptionMessage('Product details for SKU-A have changed');

        $this->service($product, $quote)->validate([$this->line()]);
    }

    public function testOfferBatchPreservesInputOrderAndPricesWhenTheCatalogAndCartAreReordered(): void
    {
        $a = $this->product();
        $b = $this->product(['id' => 22, 'sku' => 'SKU-B']);
        $catalog = $this->createMock(Collection::class);
        $catalog->expects(self::once())->method('setStoreId')->with(2)->willReturnSelf();
        $catalog->expects(self::once())->method('addIdFilter')->with([22, 15])->willReturnSelf();
        foreach (['addAttributeToSelect', 'addWebsiteNamesToResult', 'load', 'addCategoryIds', 'addOptionsToResult'] as $method) {
            $catalog->expects(self::once())->method($method)->willReturnSelf();
        }
        $catalog->expects(self::once())->method('getItems')->willReturn([15 => $a, 22 => $b]);
        $collections = $this->createMock(CollectionFactory::class);
        $collections->expects(self::once())->method('create')->willReturn($catalog);
        $resource = $this->createStub(ProductResource::class);
        $resource->method('getProductsIdsBySkus')->willReturn(['SKU-A' => 15, 'SKU-B' => 22]);
        $quote = $this->quote([
            $this->item($a, ['kramkit_rfq_item_id' => 2]),
            $this->item($b, ['sku' => 'SKU-B', 'product_id' => 22, 'kramkit_rfq_item_id' => 1]),
        ]);
        $quote->expects(self::never())->method('addProduct');
        $lines = $this->createMock(Lines::class);
        $lines->expects(self::once())->method('addStandalone')->with(
            $quote,
            self::callback(static fn(array $items): bool => array_column($items, 'product_id') === [22, 15]),
            [15 => $a, 22 => $b]
        );
        $service = $this->service($a, $quote, resource: $resource, lines: $lines, collections: $collections);
        $sale = $service->forSale(['customer_id' => 113, 'store_id' => 2], "SKU-B,1,14\nSKU-A,1,9");
        self::assertSame([22 => '14.0000', 15 => '9.0000'], $sale['prices']);
        self::assertSame(['SKU-B', 'SKU-A'], array_column($sale['items'], 'sku'));
        self::assertSame([null, null], array_column($sale['items'], 'target_price'));
    }

    public function testOfferBatchRejectsDuplicateCatalogIdsBeforeBuildingAnOffer(): void
    {
        $resource = $this->createStub(ProductResource::class);
        $resource->method('getProductsIdsBySkus')->willReturn(['SKU-A' => 15]);
        $collections = $this->createMock(CollectionFactory::class);
        $collections->expects(self::never())->method('create');
        $quote = $this->quote();
        $quote->expects(self::never())->method('addProduct');
        $service = $this->service($this->product(), $quote, resource: $resource, collections: $collections);
        $this->expectExceptionMessage('Row 2 repeats a product');
        $service->forSale(['customer_id' => 113, 'store_id' => 2], "SKU-A,1,14\nsku-a,1,9");
    }

    private function service(
        Product $product,
        Quote $quote,
        ?CartSnapshot $snapshot = null,
        ?ProductResource $resource = null,
        ?Lines $lines = null,
        ?CollectionFactory $collections = null
    ): Products {
        $access = $this->createStub(Access::class);
        $access->method('buyer')->willReturn(['store_id' => 2, 'customer_id' => 113]);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($quote->getStore());
        $quotes = $this->createStub(QuoteFactory::class);
        $quotes->method('create')->willReturn($quote);
        $repository = $this->createStub(ProductRepositoryInterface::class);
        $repository->method('getById')->willReturnMap([[15, false, 2, true, $product]]);
        $locale = $this->createStub(ResolverInterface::class);
        $locale->method('getLocale')->willReturn('de_DE');
        $carts = $this->createMock(CartRepositoryInterface::class);
        $carts->expects(self::never())->method('getActiveForCustomer');
        return new Products(
            $access,
            new Import(),
            $this->createStub(Eligibility::class),
            $repository,
            $resource ?? $this->createStub(ProductResource::class),
            $stores,
            $quotes,
            $snapshot ?? new CartSnapshot($access, $carts, $stores),
            $lines ?? $this->createStub(Lines::class),
            $locale,
            $collections ?? $this->createStub(CollectionFactory::class)
        );
    }

    private function quote(array $items = []): Quote&MockObject
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(2);
        $store->method('getWebsiteId')->willReturn(3);
        $quote = $this->createPartialMock(Quote::class, [
            'addProduct', 'getAllVisibleItems', 'getStore', 'getStoreId', 'getCustomerGroupId', 'getId',
        ]);
        $quote->method('getStore')->willReturn($store);
        $quote->method('getStoreId')->willReturn(2);
        $quote->method('getCustomerGroupId')->willReturn(4);
        $quote->method('getAllVisibleItems')->willReturn($items);
        return $quote;
    }

    private function product(array $data = []): Product
    {
        $type = $data['type_instance'] ?? $this->createStub(Simple::class);
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($data['id'] ?? 15);
        $product->method('getSku')->willReturn($data['sku'] ?? 'SKU-A');
        $product->method('getTypeId')->willReturn($data['type'] ?? 'simple');
        $product->method('getTypeInstance')->willReturn($type);
        $product->method('getStoreId')->willReturn(2);
        $product->method('getWebsiteIds')->willReturn($data['websites'] ?? [3]);
        $product->method('getStatus')->willReturn($data['status'] ?? 1);
        $product->method('getVisibility')->willReturn($data['visibility'] ?? 4);
        $product->method('isSalable')->willReturn($data['salable'] ?? true);
        $product->method('getOptions')->willReturn($data['options'] ?? []);
        $product->method('getOptionById')->willReturnCallback(static fn(int $id) => $data['options'][$id] ?? null);
        $product->method('__call')->willReturnCallback(
            static fn(string $method) => $method === 'getRequiredOptions' ? ($data['required'] ?? false) : null
        );
        return $product;
    }

    private function item(Product $product, array $overrides = []): Item
    {
        return new class ($product, $overrides) extends Item {
            public function __construct(private readonly Product $catalogProduct, array $overrides)
            {
                $this->setData($overrides + [
                    'product_id' => 15, 'name' => 'Crème', 'qty' => '1.0000', 'sku' => 'SKU-A', 'product_type' => 'simple',
                ]);
            }

            public function getProduct()
            {
                return $this->catalogProduct;
            }
        };
    }

    private function line(string $qty = '1.0000', string $options = ''): array
    {
        return ['product_id' => 15, 'sku' => 'SKU-A', 'name' => 'Crème', 'options' => $options,
            'selection' => self::SELECTION, 'qty' => $qty];
    }
}
