<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Admin\MarginPricePreview;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Margin\Calculator;
use KramKit\RequestQuote\Model\Margin\CatalogCosts;
use KramKit\RequestQuote\Model\Margin\Guard;
use KramKit\RequestQuote\Model\OfferCalculator;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MarginPricePreviewTest extends TestCase
{
    private const REQUEST = ['request_id' => 21, 'store_id' => 2, 'currency' => 'EUR'];

    #[DataProvider('priceCases')]
    public function testSelectsTheSmallestEligiblePrice(
        string $qty,
        string $cost,
        string $floor,
        bool $checkout,
        string $price,
        string $expected
    ): void {
        $items = [['item_id' => 10, 'qty' => $qty]];
        $preview = $this->fixture($items, [10 => $cost], $floor, $checkout);
        self::assertSame([10 => $expected], $preview->prices(self::REQUEST, $items, [10 => $price]));
    }

    public static function priceCases(): array
    {
        return [
            'fill at exact floor' => ['1', '2.400000', '20', true, '', '3.00'],
            'raise to the next cent' => ['1', '2.400001', '20', true, '3.00', '3.01'],
            'preserve user formatting' => ['1', '2.400000', '20', true, '03.0100', '03.0100'],
            'retain cost precision and match rounded revenue' => ['1.0001', '1', '20', false, '1.2500', '1.2501'],
            'half-up boundary' => ['0.1', '0.0005', '0', false, '', '0.0005'],
            'rounded minimum on smallest quantity' => ['0.0001', '0', '0', false, '0.0001', '0.5000'],
            'fractional quantity at cent precision' => ['0.3333', '1', '20', true, '', '1.26'],
            'skip non-cent line totals' => ['0.3333', '1', '20', true, '10.0450', '98.53'],
            'rounded cent on smallest quantity' => ['0.0001', '0', '100', true, '', '99.50'],
            'permit a known zero cost at 100 percent' => ['1', '0', '100', true, '', '0.01'],
            'near 100 percent' => ['1', '0.000001', '99.9999', false, '', '1.0000'],
            'largest two-decimal price' => ['1', '99999999.99', '0', true, '', '99999999.99'],
        ];
    }

    public function testLiftsAndFillsAcrossLinesWithoutReducingHigherPrices(): void
    {
        $items = [
            ['item_id' => 10, 'qty' => '1'],
            ['item_id' => 11, 'qty' => '3'],
            ['item_id' => 12, 'qty' => '2.5'],
        ];
        $preview = $this->fixture($items, [10 => '4', 11 => '3.2', 12 => '8']);
        self::assertSame(
            [10 => '5.00', 11 => '4.00', 12 => '15'],
            $preview->prices(self::REQUEST, $items, [10 => '3', 11 => '', 12 => '15'])
        );
    }

    public function testRejectsPricesWhoseCombinedSubtotalExceedsTheOfferLimit(): void
    {
        $items = [['item_id' => 10, 'qty' => '99999999'], ['item_id' => 11, 'qty' => '99999999']];
        $preview = $this->fixture($items, [10 => '99999999', 11 => '99999999'], '0');
        $this->expectExceptionMessage('The offer subtotal exceeds the maximum supported amount.');
        $preview->prices(self::REQUEST, $items, [10 => '', 11 => '']);
    }

    #[DataProvider('unavailableCases')]
    public function testRejectsUnavailableOrUnpublishablePreviews(
        array $costs,
        string $floor,
        string $price,
        bool $authorized,
        bool $enabled,
        string $message
    ): void {
        $items = [['item_id' => 10, 'qty' => '1']];
        $preview = $this->fixture($items, $costs, $floor, true, $authorized, $enabled);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        $preview->prices(self::REQUEST, $items, [10 => $price]);
    }

    public static function unavailableCases(): array
    {
        return [
            'missing cost' => [[], '20', '', true, true, 'verifiable catalog cost'],
            'margin viewing denied' => [[10 => '1'], '20', '', false, true, 'preview is unavailable'],
            'margin disabled' => [[10 => '1'], '20', '', true, false, 'preview is unavailable'],
            'invalid minimum' => [[10 => '1'], '100.0001', '', true, true, 'Configure a minimum gross margin'],
            'positive cost at 100 percent' => [[10 => '1'], '100', '', true, true, 'cannot be reached'],
            'above maximum price' => [[10 => '99999999.991'], '0', '', true, true, 'cannot be reached'],
            'unsupported existing price' => [[10 => '1'], '20', '1e1', true, true, 'Enter positive unit prices'],
        ];
    }

    private function fixture(
        array $items,
        array $unitCosts,
        string $floor = '20',
        bool $checkout = true,
        bool $authorized = true,
        bool $enabled = true
    ): MarginPricePreview {
        $config = $this->createStub(Config::class);
        $config->method('marginEnabled')->willReturn($enabled);
        $config->method('minimumGrossMargin')->willReturn($floor);
        $config->method('checkoutEnabled')->willReturn($checkout);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(static fn (string $resource): bool =>
            $resource !== 'KramKit_RequestQuote::view_margin' || $authorized);
        $costs = $this->createMock(CatalogCosts::class);
        $costs->expects($authorized && $enabled && bccomp($floor, '100', 4) <= 0 ? $this->once() : $this->never())
            ->method('forRequest')->willReturn($unitCosts);
        $requests = $this->createStub(Requests::class);
        $requests->method('items')->willReturn($items);
        $offerCalculator = new OfferCalculator();
        $marginCalculator = new Calculator();
        return new MarginPricePreview(
            $config,
            new Guard($config, $authorization, $requests, $costs, $marginCalculator, $offerCalculator),
            $marginCalculator,
            $offerCalculator
        );
    }
}
