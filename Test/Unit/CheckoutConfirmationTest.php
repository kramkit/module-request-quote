<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Checkout\Confirmation;
use Magento\Customer\Model\Session;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckoutConfirmationTest extends TestCase
{
    private const STORAGE = 'kramkit_rfq_reviews';
    private const TERMS = [
        'version' => 4,
        'choices' => ['payment_method' => 'banktransfer', 'shipping_method' => 'flatrate_flatrate'],
        'totals' => ['subtotal' => '18.2500', 'grand_total' => '23.2500'],
        'address' => ['city' => 'München', 'country_id' => 'DE'],
    ];

    public function testIssuesDistinctTokensWithFifteenMinuteLifetimeAndValidatesAcrossInstances(): void
    {
        $session = $this->session();
        $confirmation = new Confirmation($session);
        $before = time();
        $first = $confirmation->issue(self::TERMS);
        $second = $confirmation->issue(self::TERMS);
        $after = time();

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $first);
        self::assertNotSame($first, $second);
        $expiry = $session->getData(self::STORAGE)[$first]['expires'];
        self::assertGreaterThanOrEqual($before + 900, $expiry);
        self::assertLessThanOrEqual($after + 900, $expiry);

        (new Confirmation($session))->validate($first, self::TERMS);
        (new Confirmation($session))->validate($second, self::TERMS);
    }

    #[DataProvider('changedTerms')]
    public function testChangedTermsInvalidateTheReviewToken(array $changes): void
    {
        $confirmation = new Confirmation($this->session());
        $token = $confirmation->issue(self::TERMS);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The checkout details have changed or the review has expired.');

        $confirmation->validate($token, array_replace_recursive(self::TERMS, $changes));
    }

    public static function changedTerms(): array
    {
        return [
            'offer version' => [['version' => 5]],
            'shipping method' => [['choices' => ['shipping_method' => 'freeshipping_freeshipping']]],
            'payment method' => [['choices' => ['payment_method' => 'checkmo']]],
            'grand total' => [['totals' => ['grand_total' => '23.2501']]],
            'contact details' => [['address' => ['city' => 'Zürich']]],
        ];
    }

    public function testCannotReuseATokenInAnotherSession(): void
    {
        $token = (new Confirmation($this->session()))->issue(self::TERMS);
        $this->expectException(LocalizedException::class);

        (new Confirmation($this->session()))->validate($token, self::TERMS);
    }

    public function testRejectsAReviewAtItsExpirationAndPrunesItOnTheNextIssue(): void
    {
        $session = $this->session();
        $confirmation = new Confirmation($session);
        $token = $confirmation->issue(self::TERMS);
        $reviews = $session->getData(self::STORAGE);
        $reviews[$token]['expires'] = time();
        $session->setData(self::STORAGE, $reviews);

        $this->expectException(LocalizedException::class);
        try {
            $confirmation->validate($token, self::TERMS);
        } finally {
            $current = $confirmation->issue(self::TERMS);
            self::assertSame([$current], array_keys($session->getData(self::STORAGE)));
        }
    }

    public function testDiscardsTheOldestReviewWhenTheSessionReachesItsLimit(): void
    {
        $session = $this->session();
        $confirmation = new Confirmation($session);
        $oldest = $confirmation->issue(self::TERMS);
        for ($index = 0; $index < 10; ++$index) {
            $newest = $confirmation->issue(self::TERMS);
        }

        self::assertCount(10, $session->getData(self::STORAGE));
        $confirmation->validate($newest, self::TERMS);
        $this->expectException(LocalizedException::class);

        $confirmation->validate($oldest, self::TERMS);
    }

    private function session(): Session
    {
        return new class extends Session {
            public function __construct()
            {
                $this->storage = new DataObject();
            }
        };
    }
}
