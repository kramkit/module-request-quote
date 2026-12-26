<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Checkout;

use Magento\Customer\Model\Session;
use Magento\Framework\Exception\LocalizedException;

/** Bind the buyer's final POST to a recent, server-calculated review in this session. */
class Confirmation
{
    private const STORAGE = 'kramkit_rfq_reviews';
    private const LIFETIME = 900;

    public function __construct(private readonly Session $session)
    {
    }

    public function issue(array $terms): string
    {
        $token = bin2hex(random_bytes(32));
        $reviews = $this->reviews();
        $reviews[$token] = ['digest' => $this->digest($terms), 'expires' => time() + self::LIFETIME];
        $this->session->setData(self::STORAGE, array_slice($reviews, -10, null, true));
        return $token;
    }

    public function validate(string $token, array $terms): void
    {
        if (!hash_equals($this->currentDigest($token), $this->digest($terms))) {
            throw $this->reviewRequired();
        }
    }

    public function assertCurrent(string $token): void
    {
        $this->currentDigest($token);
    }

    private function currentDigest(string $token): string
    {
        $review = $this->reviews()[$token] ?? null;
        if ($review === null) {
            throw $this->reviewRequired();
        }
        return $review['digest'];
    }

    private function reviewRequired(): LocalizedException
    {
        return new LocalizedException(
            __('The checkout details have changed or the review has expired. Review your totals and confirm again.')
        );
    }

    private function reviews(): array
    {
        $now = time();
        return array_filter(
            (array)$this->session->getData(self::STORAGE),
            static fn(array $entry): bool => $entry['expires'] > $now
        );
    }

    private function digest(array $terms): string
    {
        return hash('sha256', json_encode($terms, JSON_THROW_ON_ERROR));
    }
}
