<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Payment;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Stripe\StripeClient;
use Stripe\Webhook;

class Settings
{
    private const GROUP = 'kramkit_requestquote/stripe/';

    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    public function enabled(int $store): bool
    {
        if (!$this->config->isSetFlag(self::GROUP . 'enabled', ScopeInterface::SCOPE_STORE, $store)
            || !class_exists(StripeClient::class) || !class_exists(Webhook::class)
        ) {
            return false;
        }
        $key = $this->key($store);
        $supported = $this->live($store)
            ? str_starts_with($key, 'sk_live_')
            : str_starts_with($key, 'sk_test_') || self::isClaimableTestKey($key);
        return $supported && str_starts_with($this->signingSecret($store), 'whsec_');
    }

    public static function isClaimableTestKey(string $key): bool
    {
        return str_starts_with($key, 'rkcs_test_');
    }

    public function live(int $store): bool
    {
        return !$this->config->isSetFlag(self::GROUP . 'test', ScopeInterface::SCOPE_STORE, $store);
    }

    public function key(int $store): string
    {
        return (string)$this->config->getValue(self::GROUP . 'secret', ScopeInterface::SCOPE_STORE, $store);
    }

    public function signingSecret(int $store): string
    {
        return (string)$this->config->getValue(self::GROUP . 'webhook', ScopeInterface::SCOPE_STORE, $store);
    }
}
