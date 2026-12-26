<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Checkout;

use KramKit\RequestQuote\Model\OfferCalculator;
use Magento\Framework\Exception\LocalizedException;

class Offer
{
    public function __construct(private readonly OfferCalculator $calculator)
    {
    }

    /** Reconcile the header, the immutable offer and every extended amount before rebuilding the cart. */
    public function verify(array $request, int $version): void
    {
        if ((int)$request['version'] !== $version || !in_array($request['status'], ['offered', 'accepted'], true)
            || $request['order_id'] !== null
        ) {
            throw new LocalizedException(__('This offer is no longer available. Open the latest request to continue.'));
        }
        $this->assertValidUntil($request['expires_at']);
        $history = $request['history'];
        $last = array_pop($history);
        if ($request['status'] === 'accepted') {
            if (!$last || $last['action'] !== 'accept' || $last['actor_type'] !== 'buyer'
                || (int)$last['version'] !== $version
            ) {
                throw $this->inconsistent();
            }
            $last = array_pop($history);
            --$version;
        }
        if (!$last || $last['action'] !== 'offer' || $last['actor_type'] !== 'seller'
            || (int)$last['version'] !== $version || $last['expires_at'] !== $request['expires_at']
            || $last['subtotal'] !== $request['subtotal']
        ) {
            throw $this->inconsistent();
        }
        $calculation = $this->calculator->calculate($request['items'], $last['prices']);
        if ($calculation['subtotal'] !== $request['subtotal']) {
            throw $this->inconsistent();
        }
        foreach ($request['items'] as $item) {
            $amount = $calculation['items'][$item['item_id']];
            if ($amount['unit_price'] !== $item['unit_price'] || $amount['row_total'] !== $item['row_total']) {
                throw $this->inconsistent();
            }
        }
        $this->calculator->requireCheckoutPrecision($calculation);
    }

    public function assertValidUntil(?string $expiry): void
    {
        if ($expiry === null || $expiry <= gmdate('Y-m-d H:i:s')) {
            throw new LocalizedException(__('This offer has expired. Request a new offer before placing an order.'));
        }
    }

    private function inconsistent(): LocalizedException
    {
        return new LocalizedException(__('The recorded prices could not be verified. Please contact the seller.'));
    }
}
