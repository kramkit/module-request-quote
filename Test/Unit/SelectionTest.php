<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Checkout\Selection;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Option;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SelectionTest extends TestCase
{
    public function testNativeOptionsUseCanonicalValueIdsAndDateComponents(): void
    {
        $product = $this->product('simple', [3 => 'checkbox', 4 => 'date_time', 5 => 'area']);
        $data = self::plainSelection();
        $data['options'] = [
            5 => ['type' => 'area', 'value' => "Crème brûlée\nΑθήνα"],
            3 => ['type' => 'checkbox', 'value' => ['22', '20']],
            4 => ['type' => 'date_time', 'value' => '2028-02-29 07:08:00'],
        ];
        $selection = Selection::restore(json_encode($data, JSON_THROW_ON_ERROR), $product, 'Selected options');
        self::assertSame([
            'qty' => 2.5,
            'options' => [
                3 => [22, 20],
                4 => ['year' => 2028, 'month' => 2, 'day' => 29, 'hour' => 7, 'minute' => 8,
                    'date_internal' => '2028-02-29 07:08:00'],
                5 => "Crème brûlée\nΑθήνα",
            ],
        ], Selection::buyRequest($selection, 2.5)->getData());
    }

    public function testPlainLegacyVirtualLineCanBeRestored(): void
    {
        $selection = Selection::restore(null, $this->product('virtual'), '');
        self::assertTrue($selection['virtual']);
        self::assertSame(['qty' => 1.0], Selection::buyRequest($selection, 1.0)->getData());
    }

    public function testLegacyLineWithUnselectedCatalogOptionsCannotBeRestored(): void
    {
        $this->expectException(LocalizedException::class);
        Selection::restore(null, $this->product('simple', [3 => 'drop_down']), '');
    }

    #[DataProvider('invalidSelections')]
    public function testRejectsUnsafeOrIncompatibleSelection(mixed $stored, string $type, string $description = ''): void
    {
        $this->expectException(LocalizedException::class);
        Selection::restore($stored, $this->product($type, [3 => 'date', 4 => 'multiple', 5 => 'file']), $description);
    }

    public static function invalidSelections(): array
    {
        $simple = self::plainSelection();
        return [
            'legacy variant' => [null, 'configurable'],
            'legacy labeled options' => [null, 'simple', 'Colour: Red'],
            'invalid JSON' => ['{invalid', 'simple'],
            'invalid date' => [json_encode(array_replace($simple, [
                'options' => [3 => ['type' => 'date', 'value' => '2027-02-29 00:00:00']],
            ])), 'simple'],
            'nested option value' => [json_encode(array_replace($simple, [
                'options' => [4 => ['type' => 'multiple', 'value' => [['id' => 20]]]],
            ])), 'simple'],
            'duplicate value' => [json_encode(array_replace($simple, [
                'options' => [4 => ['type' => 'multiple', 'value' => [20, '20']]],
            ])), 'simple'],
            'file payload' => [json_encode(array_replace($simple, [
                'options' => [5 => ['type' => 'file', 'value' => 'attachment.pdf']],
            ])), 'simple'],
            'catalog type drift' => [json_encode(array_replace($simple, [
                'options' => [3 => ['type' => 'area', 'value' => 'Short text']],
            ])), 'simple'],
            'product type drift' => [json_encode($simple), 'virtual'],
            'hidden flag' => [json_encode($simple + ['custom_price' => '0.01']), 'simple'],
        ];
    }

    private function product(string $type, array $optionTypes = []): Product
    {
        $options = [];
        foreach ($optionTypes as $id => $optionType) {
            $option = $this->createStub(Option::class);
            $option->method('getType')->willReturn($optionType);
            $options[$id] = $option;
        }
        $product = $this->createStub(Product::class);
        $product->method('getTypeId')->willReturn($type);
        $product->method('getOptions')->willReturn(array_values($options));
        $product->method('getOptionById')->willReturnCallback(static fn(int $id) => $options[$id] ?? null);
        return $product;
    }

    private static function plainSelection(): array
    {
        return ['type' => 'simple', 'virtual' => false, 'child' => null, 'super_attribute' => [], 'options' => []];
    }
}
