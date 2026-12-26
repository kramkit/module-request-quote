<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Payment;

use Magento\Framework\Exception\LocalizedException;

/** Only explicitly supported two-decimal currencies can use hosted checkout. */
class Protocol
{
    private const CURRENCIES = ['EUR', 'USD', 'GBP', 'CAD', 'AUD', 'NZD', 'CHF', 'PLN', 'SEK', 'DKK', 'NOK'];

    public static function eligible(string $currency, string $total): bool
    {
        return in_array($currency, self::CURRENCIES, true)
            && preg_match('/^[0-9]{1,6}(\.[0-9]{1,2}0*)?$/D', $total)
            && bccomp($total, '1', 2) >= 0;
    }

    public static function cents(string $currency, string $total): int
    {
        if (!self::eligible($currency, $total)) {
            throw new LocalizedException(__('This order amount or currency is unavailable for card payment.'));
        }
        return (int)bcmul($total, '100', 0);
    }

    public static function status(array $session, array $record, int $amount, string $currency): string
    {
        $id = $session['id'] ?? '';
        if (!is_string($id) || !preg_match('/^cs_(test|live)_[a-zA-Z0-9]+$/D', $id)
            || !str_starts_with($id, $record['live'] ? 'cs_live_' : 'cs_test_')
            || ($record['session_id'] !== null && $id !== $record['session_id'])
            || ($session['livemode'] ?? null) !== (bool)$record['live']
            || ($session['client_reference_id'] ?? null) !== $record['reference']
            || ($session['mode'] ?? null) !== 'payment'
            || ($session['amount_total'] ?? null) !== $amount
            || ($session['currency'] ?? null) !== strtolower($currency)
        ) {
            throw new LocalizedException(__('The payment details could not be matched to this order.'));
        }
        $status = $session['status'] ?? '';
        $paid = $session['payment_status'] ?? '';
        if ($status === 'complete' && $paid === 'paid' && is_string($session['payment_intent'] ?? null)
            && preg_match('/^pi_[a-zA-Z0-9]+$/D', $session['payment_intent'])
        ) {
            return 'paid';
        }
        if ($status === 'expired' && $paid === 'unpaid') {
            return 'expired';
        }
        if ($status === 'open' && $paid === 'unpaid') {
            return 'open';
        }
        return 'checking';
    }

    public static function redirect(mixed $url, ?string $sessionId = null): string
    {
        if (!is_string($url)
            || !preg_match('~^https://checkout\.stripe\.com/[cg]/pay/(cs_(?:test|live)_[A-Za-z0-9]+)(?:[#?][^\s]*)?$~D', $url, $match)
            || ($sessionId !== null && $match[1] !== $sessionId)
        ) {
            throw new LocalizedException(__('The card payment page is unavailable. Please try again later.'));
        }
        return $url;
    }
}
