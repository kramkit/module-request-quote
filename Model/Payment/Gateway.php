<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Payment;

use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Stripe\Account;
use Stripe\StripeClient;
use Stripe\Webhook;

class Gateway
{
    public function __construct(private readonly Settings $settings, private readonly StoreManagerInterface $stores)
    {
    }

    /** Verify the configured account before issuing a confirmation token, outside the order transaction. */
    public function ready(int $store): bool
    {
        if (!$this->settings->enabled($store)) {
            return false;
        }
        try {
            $live = $this->settings->live($store);
            if ($live && !str_starts_with($this->stores->getStore($store)->getBaseUrl('link', true), 'https://')) {
                return false;
            }
            $key = $this->settings->key($store);
            $client = new StripeClient($key);
            $account = $client->accounts->retrieve();
            $chargesEnabled = $account->charges_enabled ?? null;
            if (!$live && Settings::isClaimableTestKey($key)) {
                // Unclaimed Stripe sandboxes can accept test payments before charges are enabled.
                $accountId = $account->id ?? null;
                return $account instanceof Account && is_bool($chargesEnabled) && is_string($accountId)
                    && preg_match('/^acct_[a-zA-Z0-9]+$/D', $accountId) === 1;
            }
            return $chargesEnabled === true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function session(array $record, int $requestId, int $amount, string $currency): array
    {
        $storeId = (int)$record['store_id'];
        $key = $this->settings->key($storeId);
        if (!class_exists(StripeClient::class) || !$key
            || $this->settings->live($storeId) !== (bool)$record['live']
            || ($record['live'] && Settings::isClaimableTestKey($key))
            || ($record['session_id'] === null && !hash_equals($record['key_hash'], hash('sha256', $key)))
        ) {
            throw new LocalizedException(__('The payment configuration has changed. Contact the store.'));
        }
        $client = new StripeClient($key);
        if ($record['session_id'] !== null) {
            return $client->checkout->sessions->retrieve($record['session_id'])->toArray();
        }
        // Never recreate a missing session outside the provider's idempotency retention window.
        if (!$this->settings->enabled($storeId) || strtotime($record['created_at'] . ' UTC') < time() - 23 * 3600) {
            throw new LocalizedException(__('Contact the store to check this payment.'));
        }
        $return = $this->stores->getStore($storeId)->getUrl('requestquote/request/view', [
            'id' => $requestId, '_secure' => true, '_nosid' => true, '_scope' => $storeId,
        ]);
        if ($record['live'] && !str_starts_with($return, 'https://')) {
            throw new LocalizedException(__('Secure checkout requires an HTTPS store URL.'));
        }
        $parameters = [
            'mode' => 'payment',
            'client_reference_id' => $record['reference'],
            // The marker controls a bounded status refresh only. It cannot authorize settlement.
            'success_url' => $return . (str_contains($return, '?') ? '&' : '?') . 'rfq_return=1',
            'cancel_url' => $return,
            'allowed_payment_method_types' => ['card'],
            'adaptive_pricing' => ['enabled' => false],
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower($currency),
                    'unit_amount' => $amount,
                    'product_data' => ['name' => 'Quote order #' . $record['order_id']],
                ],
            ]],
        ];
        return $client->checkout->sessions->create($parameters, [
            'idempotency_key' => 'rfq-' . $record['reference'],
        ])->toArray();
    }

    public function event(string $raw, string $signature, int $storeId): array
    {
        $secret = $this->settings->signingSecret($storeId);
        if (!class_exists(Webhook::class) || !$secret || strlen($raw) > 1048576) {
            throw new \UnexpectedValueException('Invalid webhook configuration or body.');
        }
        $event = Webhook::constructEvent($raw, $signature, $secret, 300);
        if (!in_array($event->type, ['checkout.session.completed', 'checkout.session.expired'], true)) {
            return [];
        }
        return $event->data->object->toArray();
    }
}
