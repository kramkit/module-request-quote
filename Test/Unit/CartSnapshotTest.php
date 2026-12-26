<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\CartSnapshot;
use KramKit\RequestQuote\Model\Guest\Cart as GuestCart;
use KramKit\RequestQuote\Model\Guest\Identity;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Option as ProductOption;
use Magento\Catalog\Model\Product\Type\Simple;
use Magento\Checkout\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Quote\Item\Option;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CartSnapshotTest extends TestCase
{
    public function testSharedCartSnapshotContainsTheDisplayedOptionsAndOnlyNativeSelectionData(): void
    {
        $snapshot = $this->snapshot();
        $result = $snapshot->preview();
        self::assertSame('EUR', $result['currency']);
        self::assertSame([[
            'product_id' => 15,
            'sku' => 'A-1',
            'name' => 'Sample',
            'options' => "Size: Tall & Slim\nColour: Red & Blue\nText: Jade &amp; André",
            'selection' => '{"type":"configurable","virtual":false,"child":{"id":16,"sku":"A-1","type":"simple"},'
                . '"super_attribute":{"19":26},"options":{"3":{"type":"drop_down","value":5},'
                . '"4":{"type":"field","value":"Jade &amp; André"}}}',
            'qty' => '1.2500',
        ]], $result['items']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $result['fingerprint']);
        self::assertSame($result, $snapshot->preview());
        self::assertNotSame($result['fingerprint'], $this->snapshot(['qty' => '3'])->preview()['fingerprint']);
        self::assertNotSame($result['fingerprint'], $this->snapshot(['attribute' => 27])->preview()['fingerprint']);
        self::assertSame($result, $this->snapshot(['untrusted' => 'https://example.test/cart'])->preview());
    }

    #[DataProvider('cartTypes')]
    public function testPromotionLinesDoNotEnterTheRequestOrChangeItsFingerprint(bool $guest): void
    {
        $data = ['guest_preview' => $guest];
        $ordinary = $this->snapshot($data)->preview();

        self::assertSame($ordinary, $this->snapshot($data + ['gifts' => true])->preview());
    }

    public static function cartTypes(): array
    {
        return ['signed-in' => [false], 'guest' => [true]];
    }

    #[DataProvider('invalidCarts')]
    public function testRejectsCartOutsideScopeOrUnsupportedLines(array $data): void
    {
        $this->expectException(LocalizedException::class);
        $this->snapshot($data)->preview();
    }

    public static function invalidCarts(): array
    {
        return [
            [['store_id' => 8]], [['customer_id' => 99]], [['currency' => 'USD']], [['qty' => '0']],
            [['qty' => '1.23456']], [['product_type' => 'bundle']], [['option_type' => 'file']],
            [['is_active' => false]], [['guest' => true]], [['error' => true]], [['hidden_option' => true]],
            [['gifts' => true, 'only_gifts' => true]],
        ];
    }

    private function snapshot(array $data = []): CartSnapshot|GuestCart
    {
        $guest = $data['guest_preview'] ?? false;
        $access = $this->createStub(Access::class);
        $access->method('buyer')->willReturn(['store_id' => 2, 'customer_id' => 15]);
        $website = $this->createStub(Website::class);
        $website->method('getStoreIds')->willReturn(['1', '2']);
        $store = $this->createStub(Store::class);
        $store->method('getCurrentCurrencyCode')->willReturn('EUR');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $stores->method('getWebsite')->willReturn($website);
        $type = $this->createStub(Simple::class);
        $type->method('getOrderOptions')->willReturn([
            'info_buyRequest' => ['uenc' => $data['untrusted'] ?? 'discard me', 'custom_price' => 0.01],
            'attributes_info' => [['label' => 'Size', 'value' => 'Tall & Slim']],
            'options' => [
                ['label' => 'Colour', 'print_value' => 'Red &amp; Blue', 'option_type' => $data['option_type'] ?? 'drop_down'],
                ['label' => 'Text', 'print_value' => 'Jade &amp; André', 'option_type' => 'field'],
            ],
        ]);
        $colour = $this->createStub(ProductOption::class);
        $colour->method('getType')->willReturn($data['option_type'] ?? 'drop_down');
        $text = $this->createStub(ProductOption::class);
        $text->method('getType')->willReturn('field');
        $product = $this->createStub(Product::class);
        $product->method('getTypeInstance')->willReturn($type);
        $product->method('getTypeId')->willReturn($data['product_type'] ?? 'configurable');
        $product->method('getOptionById')->willReturnMap([[3, $colour], [4, $text]]);
        $optionValues = [
            'info_buyRequest' => '{"custom_price":0.01,"reset_count":1}',
            'attributes' => json_encode([19 => $data['attribute'] ?? 26], JSON_THROW_ON_ERROR),
            'simple_product' => '16',
            'product_qty_16' => '1',
            'option_ids' => '3,4',
            'option_3' => '5',
            'option_4' => 'Jade &amp; André',
        ];
        if (!empty($data['hidden_option'])) {
            $optionValues['additional_options'] = '[{"label":"Extra","value":"Other"}]';
        }
        $nativeOptions = [];
        foreach ($optionValues as $code => $value) {
            $option = $this->createStub(Option::class);
            $option->method('getValue')->willReturn($value);
            $nativeOptions[$code] = $option;
        }
        $child = $this->createStub(Item::class);
        $child->method('__call')->willReturnCallback(static fn(string $method) => $method === 'getProductId' ? 16 : null);
        $child->method('getProductType')->willReturn('simple');
        $child->method('getSku')->willReturn('A-1');
        $child->method('getOptionsByCode')->willReturn([]);
        $line = $this->createStub(Item::class);
        $line->method('getProduct')->willReturn($product);
        $line->method('getId')->willReturn(1);
        $line->method('getChildren')->willReturn([$child]);
        $line->method('getOptionByCode')->willReturnCallback(static fn(string $code) => $nativeOptions[$code] ?? null);
        $line->method('getOptionsByCode')->willReturn($nativeOptions);
        $line->method('__call')->willReturnCallback(static fn(string $method) => $method === 'getProductId' ? 15 : null);
        $line->method('getQty')->willReturn($data['qty'] ?? '1.25');
        $line->method('getProductType')->willReturn($data['product_type'] ?? 'configurable');
        $line->method('getSku')->willReturn('A-1');
        $line->method('getName')->willReturn('Sample');
        $lines = empty($data['only_gifts']) ? [$line] : [];
        if (!empty($data['gifts'])) {
            $storedGift = $this->createStub(Item::class);
            $storedGift->method('getData')->willReturnCallback(
                static fn (string $key): ?int => $key === 'kramkit_gift_id' ? 12 : null
            );
            $giftOption = $this->createStub(Option::class);
            $giftOption->method('getValue')->willReturn('13');
            $optionGift = $this->createStub(Item::class);
            $optionGift->method('getOptionByCode')->willReturnMap([['kramkit_gift', $giftOption]]);
            $lines[] = $storedGift;
            $lines[] = $optionGift;
        }
        $cart = $this->createStub(Quote::class);
        $cart->method('getId')->willReturn(11);
        $cart->method('getAllVisibleItems')->willReturn($lines);
        $cart->method('getStoreId')->willReturn($data['store_id'] ?? 1);
        $cart->method('getIsActive')->willReturn($data['is_active'] ?? true);
        $cart->method('getCustomerIsGuest')->willReturn($data['guest'] ?? $guest);
        $cart->method('__call')->willReturnCallback(static fn(string $method) => match ($method) {
            'getCustomerId' => $data['customer_id'] ?? ($guest ? null : 15),
            'getQuoteCurrencyCode' => $data['currency'] ?? 'EUR',
            'getHasError' => $data['error'] ?? false,
            default => null,
        });
        $repository = $this->createStub(CartRepositoryInterface::class);
        $repository->method('getActiveForCustomer')->willReturn($cart);
        $snapshot = new CartSnapshot($access, $repository, $stores);
        if (!$guest) {
            return $snapshot;
        }

        $repository->method('getActive')->willReturn($cart);
        $identity = $this->createStub(Identity::class);
        $identity->method('scope')->willReturn(['store_id' => 1]);
        $checkout = $this->createStub(Session::class);
        $checkout->method('getQuoteId')->willReturn(11);
        return new GuestCart($identity, $checkout, $repository, $snapshot, $stores);
    }
}
