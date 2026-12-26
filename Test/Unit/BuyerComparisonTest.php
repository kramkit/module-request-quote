<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Block\Buyer\QuotePage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class BuyerComparisonTest extends TestCase
{
    private QuotePage $page;

    protected function setUp(): void
    {
        $this->page = (new ReflectionClass(QuotePage::class))->newInstanceWithoutConstructor();
    }

    public function testUsesTheLastTwoOffersEvenWhenOtherVersionsIntervene(): void
    {
        $comparison = $this->page->offerComparison([
            ['version' => 1, 'action' => 'submit', 'subtotal' => null],
            ['version' => 2, 'action' => 'offer', 'subtotal' => '120.0000', 'prices' => [7 => '120.0000']],
            ['version' => 3, 'action' => 'counter', 'subtotal' => null],
            ['version' => 4, 'action' => 'offer', 'subtotal' => '100.0000', 'prices' => [7 => '100.0000']],
            ['version' => 5, 'action' => 'counter', 'subtotal' => null],
            ['version' => 6, 'action' => 'offer', 'subtotal' => '84.0000', 'prices' => [7 => '84.0000']],
            ['version' => 7, 'action' => 'accept', 'subtotal' => null],
        ], 'EUR');

        self::assertNotNull($comparison);
        self::assertSame(4, $comparison['previous_version']);
        self::assertSame(6, $comparison['latest_version']);
        self::assertSame([7 => '100.0000'], $comparison['previous_prices']);
        self::assertSame('100.0000', $comparison['previous_subtotal']);
        self::assertSame('84.0000', $comparison['latest_subtotal']);
        self::assertSame('16.0000 EUR less than the previous offer', (string)$comparison['difference']);
    }

    #[DataProvider('subtotalDifferences')]
    public function testDescribesTheExactChangeInSubtotal(string $previous, string $latest, string $expected): void
    {
        $comparison = $this->page->offerComparison([
            ['version' => 2, 'action' => 'offer', 'subtotal' => $previous, 'prices' => [7 => $previous]],
            ['version' => 4, 'action' => 'offer', 'subtotal' => $latest, 'prices' => [7 => $latest]],
        ], 'EUR');

        self::assertNotNull($comparison);
        self::assertSame($expected, (string)$comparison['difference']);
    }

    public static function subtotalDifferences(): iterable
    {
        yield ['9999999999999999.9998', '9999999999999999.9999', '0.0001 EUR more than the previous offer'];
        yield ['9999999999999999.9999', '9999999999999999.9998', '0.0001 EUR less than the previous offer'];
        yield ['42.0000', '42.0000', 'Same subtotal as the previous offer'];
    }

    public function testDoesNotCompareFewerThanTwoOffers(): void
    {
        self::assertNull($this->page->offerComparison([], 'EUR'));
        self::assertNull($this->page->offerComparison([
            ['version' => 1, 'action' => 'submit', 'subtotal' => null],
            ['version' => 2, 'action' => 'offer', 'subtotal' => '4.0000', 'prices' => [7 => '4.0000']],
            ['version' => 3, 'action' => 'decline', 'subtotal' => null],
        ], 'EUR'));
    }
}
