<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Basket\Import;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BasketImportTest extends TestCase
{
    public function testParsesSpreadsheetRowsWithDefaultsAndExactDecimals(): void
    {
        $text = "\xEF\xBB\xBFÉcran-α\r\n\r\n\"Kit, large\"\t2.7500\t31.5\r\"Set, \"\"blue\"\"\" ,,2\nβ-03,1.25,";

        self::assertSame([
            ['row' => 1, 'sku' => 'Écran-α', 'qty' => '1.0000', 'target_price' => null],
            ['row' => 3, 'sku' => 'Kit, large', 'qty' => '2.7500', 'target_price' => '31.5000'],
            ['row' => 4, 'sku' => 'Set, "blue"', 'qty' => '1.0000', 'target_price' => '2.0000'],
            ['row' => 5, 'sku' => 'β-03', 'qty' => '1.2500', 'target_price' => null],
        ], (new Import())->parse($text));
    }

    public function testLimitsRowsWithoutRemovingRepeatedSkus(): void
    {
        self::assertCount(100, (new Import())->parse(str_repeat("SKU\n", 100)));
        $this->expectExceptionMessage('Row 101 exceeds the limit');
        (new Import())->parse(str_repeat("SKU\n", 101));
    }

    #[DataProvider('invalidRows')]
    public function testReportsInvalidRows(string $line, string $expected): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($expected);
        (new Import())->parse("TEST\n\n" . $line);
    }

    public static function invalidRows(): array
    {
        return [
            ['SKU,0', 'Row 3 needs a positive quantity'],
            ['SKU,1.12345', 'Row 3 needs a positive quantity'],
            ['SKU,1,123456789', 'Row 3 needs a positive target price'],
            ['SKU,1,-5', 'Row 3 needs a positive target price'],
            ['SKU,1,1,1', 'Use up to three columns on row 3'],
            ['"SKU,1', 'Use up to three columns on row 3'],
            [",1", 'Row 3 needs a valid SKU'],
            ["ABC\x00,1", 'Row 3 needs a valid SKU'],
        ];
    }
}
