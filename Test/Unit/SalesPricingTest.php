<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Admin\ProposalPricing;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SalesPricingTest extends TestCase
{
    public function testCopiesOnlyBuyerTargetPrices(): void
    {
        $items = [
            ['item_id' => 12, 'target_price' => '19.2345'],
            ['item_id' => 13, 'target_price' => null],
            ['item_id' => 14],
        ];
        self::assertSame(
            [12 => '19.2345', 13 => '10.99', 14 => ''],
            (new ProposalPricing())->copyTargets($items, [12 => '20', 13 => '10.99', 14 => ''])
        );
    }

    #[DataProvider('adjustments')]
    public function testAppliesExactPercentAndPreservesBlankPrices(
        string $input,
        string $percentage,
        bool $checkout,
        string $expected
    ): void {
        self::assertSame(
            [12 => $expected, 13 => ''],
            (new ProposalPricing())->adjust([12 => $input, 13 => ''], $percentage, $checkout)
        );
    }

    public static function adjustments(): array
    {
        return [
            ['2.99', '+10', true, '3.29'],
            ['0.30', '-5', true, '0.29'],
            ['10.0005', '-10', false, '9.0005'],
            ['100.0000', '0.0001', false, '100.0001'],
            ['10000000.0015', '0.0001', false, '10000010.0015'],
        ];
    }

    #[DataProvider('invalidAdjustments')]
    public function testRejectsInvalidOrUnsupportedAdjustments(array $prices, mixed $percentage): void
    {
        $this->expectException(LocalizedException::class);
        (new ProposalPricing())->adjust($prices, $percentage, true);
    }

    public static function invalidAdjustments(): array
    {
        return [
            [[12 => '2'], '-100'],
            [[12 => '2'], '1e1'],
            [[12 => '2'], ['2']],
            [[12 => '2'], '0.00001'],
            [[12 => ''], '10'],
            [[12 => '2', 13 => 'oops'], '10'],
            [[12 => '0.01'], '-90'],
            [[12 => '99999999'], '10'],
        ];
    }
}
