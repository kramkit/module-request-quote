<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Checkout\Offer;
use KramKit\RequestQuote\Model\OfferCalculator;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckoutOfferTest extends TestCase
{
    public function testVerifiesCurrentOfferAndItsSubsequentBuyerAcceptance(): void
    {
        $offer = new Offer(new OfferCalculator());
        $request = self::request();

        $offer->verify($request, 4);
        $offer->verify(self::accept($request), 5);

        $this->addToAssertionCount(2);
    }

    #[DataProvider('unavailableOffers')]
    public function testRejectsOffersThatCanNoLongerBePlaced(array $changes, int $version): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('This offer is no longer available.');

        (new Offer(new OfferCalculator()))->verify(array_replace(self::request(), $changes), $version);
    }

    public static function unavailableOffers(): array
    {
        return [
            'stale request version' => [[], 3],
            'wrong status' => [['status' => 'declined'], 4],
            'already ordered' => [['order_id' => 38], 4],
        ];
    }

    #[DataProvider('expiredOffers')]
    public function testRejectsOffersWithoutRemainingValidity(?string $expiry): void
    {
        $request = self::request();
        $request['expires_at'] = $expiry;
        $request['history'][0]['expires_at'] = $expiry;

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('This offer has expired.');

        (new Offer(new OfferCalculator()))->verify($request, 4);
    }

    public static function expiredOffers(): array
    {
        return [
            'expiry absent' => [null],
            'expiry elapsed' => ['2000-01-01 00:00:00'],
        ];
    }

    #[DataProvider('inconsistentOffers')]
    public function testRejectsInconsistentAmountsAndAuditHistory(bool $accepted, array $changes): void
    {
        $request = $accepted ? self::accept(self::request()) : self::request();

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The recorded prices could not be verified.');

        (new Offer(new OfferCalculator()))->verify(array_replace_recursive($request, $changes), $request['version']);
    }

    public static function inconsistentOffers(): array
    {
        return [
            'request subtotal changed' => [false, ['subtotal' => '26.7501']],
            'stored unit price changed' => [false, ['items' => [0 => ['unit_price' => '7.2501']]]],
            'stored row total changed' => [false, ['items' => [1 => ['row_total' => '12.2501']]]],
            'seller price changed' => [false, ['history' => [0 => ['prices' => [11 => '7.2501']]]]],
            'recorded expiry changed' => [false, ['history' => [0 => ['expires_at' => '2099-02-01 00:00:00']]]],
            'offer action recorded by buyer' => [false, ['history' => [0 => ['actor_type' => 'buyer']]]],
            'accepted status without acceptance' => [false, ['status' => 'accepted']],
            'acceptance recorded by seller' => [true, ['history' => [1 => ['actor_type' => 'seller']]]],
            'acceptance has wrong version' => [true, ['history' => [1 => ['version' => 4]]]],
            'accepted offer is not the preceding version' => [true, ['history' => [0 => ['version' => 3]]]],
        ];
    }

    private static function request(): array
    {
        return [
            'version' => 4,
            'status' => 'offered',
            'order_id' => null,
            'expires_at' => '2099-01-01 00:00:00',
            'subtotal' => '26.7500',
            'items' => [
                ['item_id' => 11, 'qty' => '2.0000', 'unit_price' => '7.2500', 'row_total' => '14.5000'],
                ['item_id' => 15, 'qty' => '1.2500', 'unit_price' => '9.8000', 'row_total' => '12.2500'],
            ],
            'history' => [[
                'action' => 'offer',
                'actor_type' => 'seller',
                'version' => 4,
                'expires_at' => '2099-01-01 00:00:00',
                'subtotal' => '26.7500',
                'prices' => [11 => '7.25', 15 => '9.8'],
            ]],
        ];
    }

    private static function accept(array $request): array
    {
        $request['status'] = 'accepted';
        $request['version'] = 5;
        $request['history'][] = ['action' => 'accept', 'actor_type' => 'buyer', 'version' => 5];
        return $request;
    }
}
