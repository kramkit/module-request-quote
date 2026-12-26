<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\OfferCalculator;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OfferCalculatorTest extends TestCase
{
    public function testOrderConversionKeepsExactCentAmounts(): void
    {
        $calculator = new OfferCalculator();
        $offer = $calculator->calculate([['item_id' => 1, 'qty' => '0.5']], [1 => '1.24']);
        $calculator->requireCheckoutPrecision($offer);
        self::assertSame('0.6200', $offer['subtotal']);
    }

    #[DataProvider('fractionalCents')]
    public function testOnlyManualOffersCanContainFractionalCents(string $qty, string $price): void
    {
        $calculator = new OfferCalculator();
        $offer = $calculator->calculate([['item_id' => 1, 'qty' => $qty]], [1 => $price]);
        $this->expectException(LocalizedException::class);
        $calculator->requireCheckoutPrecision($offer);
    }

    public static function fractionalCents(): array
    {
        return [['0.5', '1.23'], ['2', '1.235']];
    }

    public function testRoundsEachLineHalfUpAndSumsStoredAmounts(): void
    {
        $result = (new OfferCalculator())->calculate(
            [
                ['item_id' => '12', 'qty' => '0.5', 'sku' => 'A'],
                ['item_id' => 13, 'qty' => '1.2345'],
                ['item_id' => 14, 'qty' => '0.0001']
            ],
            [12 => '0.0001', 13 => '2', 14 => '0.5']
        );
        self::assertSame([
            'items' => [
                12 => ['unit_price' => '0.0001', 'row_total' => '0.0001'],
                13 => ['unit_price' => '2.0000', 'row_total' => '2.4690'],
                14 => ['unit_price' => '0.5000', 'row_total' => '0.0001']
            ],
            'subtotal' => '2.4692'
        ], $result);
    }

    public function testAcceptsMaximumSubtotal(): void
    {
        $result = (new OfferCalculator())->calculate(
            [['item_id' => 1, 'qty' => '99999999.9999'], ['item_id' => 2, 'qty' => '1']],
            [1 => '99999999.9999', 2 => '19999.9999']
        );
        self::assertSame('9999999999980000.0000', $result['items'][1]['row_total']);
        self::assertSame('9999999999999999.9999', $result['subtotal']);
    }

    #[DataProvider('invalidDecimals')]
    public function testRejectsInvalidPricesAndQuantities(mixed $value): void
    {
        $calculator = new OfferCalculator();
        foreach ([[[['item_id' => 1, 'qty' => '1']], [1 => $value]],
                  [[['item_id' => 1, 'qty' => $value]], [1 => '1']]] as [$items, $prices]) {
            try {
                $calculator->calculate($items, $prices);
                self::fail('Expected an invalid decimal to be rejected.');
            } catch (LocalizedException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public static function invalidDecimals(): iterable
    {
        foreach (['', '0', '0.0000', '-1', '+1', '1e2', '1E-2', '1.00001', '100000000',
                  ' 1', '1 ', "1\n", '.5', '1.', '1,2', 'NaN', 1, 1.5, null, [], true] as $value) {
            yield [$value];
        }
    }

    #[DataProvider('invalidMaps')]
    public function testRejectsInvalidItemAndPriceMaps(array $items, array $prices): void
    {
        $this->expectException(LocalizedException::class);
        (new OfferCalculator())->calculate($items, $prices);
    }

    public static function invalidMaps(): iterable
    {
        $item = ['item_id' => 1, 'qty' => '1'];
        yield [[], []];
        yield [[1 => $item], [1 => '1']];
        yield [[$item], []];
        yield [[$item], [1 => '1', 2 => '2']];
        yield [[$item], [2 => '1']];
        yield [[$item], ['01' => '1']];
        yield [[$item, $item], [1 => '1', 2 => '2']];
        yield [[['item_id' => 0, 'qty' => '1']], [0 => '1']];
        yield [[['item_id' => '01', 'qty' => '1']], ['01' => '1']];
        yield [[['item_id' => 1.0, 'qty' => '1']], [1 => '1']];
        yield [[null], [1 => '1']];
        yield [[['qty' => '1']], [1 => '1']];
    }

    public function testRejectsAmountsThatRoundToZero(): void
    {
        $this->expectException(LocalizedException::class);
        (new OfferCalculator())->calculate([['item_id' => 1, 'qty' => '0.4999']], [1 => '0.0001']);
    }

    public function testRejectsSubtotalOverflow(): void
    {
        $this->expectException(LocalizedException::class);
        (new OfferCalculator())->calculate(
            [['item_id' => 1, 'qty' => '99999999.9999'], ['item_id' => 2, 'qty' => '1']],
            [1 => '99999999.9999', 2 => '20000']
        );
    }
}
