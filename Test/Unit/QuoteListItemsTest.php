<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Basket\Items;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class QuoteListItemsTest extends TestCase
{
    private const LINE = [
        'product_id' => 32, 'sku' => 'HANDLE-4', 'name' => 'Handle', 'selection' => '{}', 'qty' => '2',
        'target_price' => '12.25', 'options' => '', 'buyer_note' => 'Brushed finish',
    ];

    public function testCombineMatchingSelectionsAndKeepPersonalizationsSeparate(): void
    {
        $service = new Items();
        $first = $service->append([], [self::LINE]);
        $items = $service->append($first, [
            ['qty' => '0.25', 'target_price' => null, 'buyer_note' => ''] + self::LINE,
            ['selection' => '{"options":{"22":"Black"}}'] + self::LINE,
        ]);
        self::assertCount(2, $items);
        self::assertSame(['2.2500', '2.0000'], array_column($items, 'qty'));
        self::assertSame($first[0]['key'], $items[0]['key']);
        self::assertSame('Brushed finish', $items[0]['buyer_note']);
        self::assertSame('12.2500', $items[0]['target_price']);
    }

    public function testOnlyEditableFieldsAreCopiedBack(): void
    {
        $service = new Items();
        $saved = $service->append([], [self::LINE]);
        $key = $saved[0]['key'];
        $change = $service->changes([$key => [
            'qty' => '4', 'target_price' => '', 'product_id' => 1, 'unit_price' => '0.01', 'buyer_note' => '東京',
        ]]);
        $result = $service->apply($saved, $change);
        self::assertSame(32, $result[0]['product_id']);
        self::assertSame('4.0000', $result[0]['qty']);
        self::assertNull($result[0]['target_price']);
        self::assertSame('東京', $result[0]['buyer_note']);
        self::assertArrayNotHasKey('unit_price', $result[0]);
        self::assertSame([], $service->apply($saved, $service->changes([$key => ['remove' => '1']])));
    }

    public function testCannotReplaceAnItemWithAnotherKey(): void
    {
        $service = new Items();
        $this->expectException(LocalizedException::class);
        $service->apply($service->append([], [self::LINE]), [str_repeat('a', 64) => null]);
    }

    #[DataProvider('invalidEntries')]
    public function testNoSilentMergeOrMalformedAmounts(array $changes): void
    {
        $this->expectException(LocalizedException::class);
        (new Items())->append([], [self::LINE, $changes + self::LINE]);
    }

    public static function invalidEntries(): array
    {
        return [
            [['qty' => '99999999']], [['qty' => '0']], [['qty' => '1e4']], [['target_price' => '2.00001']],
            [['target_price' => '13']], [['buyer_note' => 'Another finish']], [['buyer_note' => ['array']]],
            [['buyer_note' => str_repeat('é', 501)]],
        ];
    }

    public function testLimitAppliesToDistinctLines(): void
    {
        $rows = [];
        for ($i = 1; $i <= 101; ++$i) {
            $rows[] = ['product_id' => $i] + self::LINE;
        }
        $this->expectException(LocalizedException::class);
        (new Items())->append([], $rows);
    }
}
