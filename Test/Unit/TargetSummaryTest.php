<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Reporting\Performance;
use KramKit\RequestQuote\ViewModel\Targets;
use PHPUnit\Framework\TestCase;

class TargetSummaryTest extends TestCase
{
    private const ITEMS = [
        ['item_id' => 5, 'qty' => '3', 'unit_price' => '12', 'target_price' => '10'],
        ['item_id' => 6, 'qty' => '1.5', 'unit_price' => '16', 'target_price' => '20'],
        ['item_id' => 7, 'qty' => '1000', 'unit_price' => '100', 'target_price' => null],
    ];

    public function testPartialTargetsUseTheSameLinesAndExposeOffsettingPrices(): void
    {
        $summary = (new Targets())->summarize(self::ITEMS);
        self::assertSame([
            'count' => 2, 'total' => 3, 'target' => '60.0000', 'offered' => '60.0000',
            'delta' => '0.0000', 'above' => 1,
        ], $summary);
    }

    public function testIncompletePreviewDoesNotMixInOldPrices(): void
    {
        $targets = new Targets();
        self::assertNull($targets->summarize(self::ITEMS, [5 => '10'])['delta']);
        self::assertNull($targets->summarize(self::ITEMS, [5 => '10', 6 => 'bad'])['above']);
        self::assertNull($targets->summarize([self::ITEMS[2]]));
        $preview = $targets->summarize(self::ITEMS, [5 => '10', 6 => '10.0011']);
        self::assertSame('45.0017', $preview['offered']);
        self::assertSame('-14.9983', $preview['delta']);
    }

    public function testRatesUseAllRequestsAndNeverDivideByZero(): void
    {
        self::assertSame('33.3%', Performance::conversion(1, 3));
        self::assertSame('—', Performance::conversion(0, 0));
        self::assertSame('100.0%', Performance::conversion(2, 2));
    }
}
