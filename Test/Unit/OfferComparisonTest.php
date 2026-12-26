<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\OfferCalculator;
use KramKit\RequestQuote\Model\OfferComparison;
use KramKit\RequestQuote\Model\PrintableOffer;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Model/OfferCalculator.php';
require_once dirname(__DIR__, 2) . '/Model/PrintableOffer.php';
require_once dirname(__DIR__, 2) . '/Model/OfferComparison.php';

final class OfferComparisonTest extends TestCase
{
    private function request(): array
    {
        $events = [];
        foreach ([2 => '10.0000', 4 => '12.0000', 7 => '9.0000'] as $version => $price) {
            $events[] = ['version' => $version, 'action' => 'offer', 'actor_type' => 'seller',
                'prices' => [1 => $price], 'subtotal' => $price, 'created_at' => '2030-01-01 00:00:00',
                'expires_at' => '2030-02-01 00:00:00', 'message' => 'Version ' . $version];
        }
        $events[] = ['version' => 8, 'action' => 'offer', 'actor_type' => 'buyer'];
        return ['request_id' => 1, 'status' => 'offered', 'currency' => 'EUR',
            'items' => [['item_id' => 1, 'name' => 'Part', 'sku' => 'A', 'options' => 'Finish: black', 'qty' => '1.0000']],
            'history' => $events];
    }

    private function comparison(): OfferComparison
    {
        return new OfferComparison(new PrintableOffer(new OfferCalculator()));
    }

    public function testDefaultsToLatestSellerOffersAndCalculatesDelta(): void
    {
        $result = $this->comparison()->build($this->request(), null, null, 'Store', '2030-01-15 00:00:00');
        self::assertSame([2, 4, 7], $result['versions']);
        self::assertSame([4, 7], $result['selected']);
        self::assertSame('-3.0000', $result['delta']);
        self::assertSame('-25.00', $result['percent']);
        self::assertSame('Finish: black', $result['offers'][0]['items'][0]['options']);
        self::assertSame('superseded', $result['offers'][0]['status']);
        self::assertSame('current', $result['offers'][1]['status']);
    }

    public function testAnyTwoVersionsAreOrderedAndSameVersionShowsAnError(): void
    {
        $result = $this->comparison()->build($this->request(), '7', '2', 'Store', '2030-03-01 00:00:00');
        self::assertSame([2, 7], $result['selected']);
        self::assertSame('-1.0000', $result['delta']);
        self::assertSame('expired', $result['offers'][1]['status']);
        self::assertTrue($this->comparison()->build($this->request(), '2', '2', 'Store', '2030-01-15 00:00:00')['error']);
    }

    public function testLinesShowSignedDifferencesAndUnchangedPrices(): void
    {
        $request = $this->request();
        $request['items'][] = [
            'item_id' => 2, 'name' => 'Unchanged part', 'sku' => 'B', 'options' => '', 'qty' => '2.0000',
        ];
        foreach ($request['history'] as &$event) {
            if ($event['actor_type'] !== 'seller') {
                continue;
            }
            $event['prices'][2] = '1.0000';
            $event['subtotal'] = bcadd($event['subtotal'], '2', 4);
        }
        unset($event);
        $down = $this->comparison()->build($request, '4', '7', 'Store', '2030-01-15 00:00:00');
        self::assertTrue($down['lines'][0]['changed']);
        self::assertSame('-3.0000', $down['lines'][0]['signed_delta']);
        self::assertFalse($down['lines'][1]['changed']);
        self::assertSame('+0.0000', $down['lines'][1]['signed_delta']);
        $up = $this->comparison()->build($request, '2', '4', 'Store', '2030-01-15 00:00:00');
        self::assertSame('+2.0000', $up['lines'][0]['signed_delta']);
    }

    public function testPercentageRoundsHalfUpForBothSigns(): void
    {
        $request = $this->request();
        $request['history'][0]['prices'][1] = '80.0000';
        $request['history'][0]['subtotal'] = '80.0000';
        foreach (['80.0040' => '+0.01', '79.9960' => '-0.01', '80.0039' => '0.00',
            '79.9961' => '0.00'] as $later => $expected) {
            $request['history'][1]['prices'][1] = $later;
            $request['history'][1]['subtotal'] = $later;
            $result = $this->comparison()->build($request, '2', '4', 'Store', '2030-01-15 00:00:00');
            self::assertSame($expected, $result['signed_percent']);
        }
    }

    public function testRejectsNonSellerAndIncompleteSelections(): void
    {
        $this->expectException(NoSuchEntityException::class);
        $this->comparison()->build($this->request(), '2', '8', 'Store', '2030-01-15 00:00:00');
    }

    public function testBothSelectedAmountsAreVerified(): void
    {
        $request = $this->request();
        $request['history'][0]['subtotal'] = '11.0000';
        $this->expectException(LocalizedException::class);
        $this->comparison()->build($request, '2', '7', 'Store', '2030-01-15 00:00:00');
    }
}
