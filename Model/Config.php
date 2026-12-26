<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    private const GROUP = 'kramkit_requestquote/general/';

    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    public function checkoutEnabled(int $storeId): bool
    {
        return $this->isEnabled($storeId)
            && $this->config->isSetFlag(self::GROUP . 'checkout', ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function salesEnabled(int $storeId): bool
    {
        return $this->isEnabled($storeId)
            && $this->config->isSetFlag(self::GROUP . 'sales_enabled', ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function guestEnabled(int $storeId): bool
    {
        return $this->isEnabled($storeId)
            && $this->config->isSetFlag(self::GROUP . 'guest', ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function marginEnabled(int $storeId): bool
    {
        return $this->config->isSetFlag('kramkit_requestquote/margin/enabled', ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function independentApproval(int $storeId): bool
    {
        return $this->marginEnabled($storeId) && $this->config->isSetFlag(
            'kramkit_requestquote/margin/independent_approval',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function minimumGrossMargin(int $storeId): string
    {
        return (string)$this->config->getValue(
            'kramkit_requestquote/margin/minimum',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function notificationsEnabled(int $storeId): bool
    {
        return $this->isEnabled($storeId)
            && $this->config->isSetFlag(self::GROUP . 'notifications', ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function reportLifetime(): int
    {
        $seconds = filter_var($this->config->getValue(self::GROUP . 'report_ttl'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => 900],
        ]);
        return $seconds === false ? 120 : $seconds;
    }

    public function dailyLimit(int $storeId): int
    {
        $limit = $this->config->getValue(self::GROUP . 'daily_limit', ScopeInterface::SCOPE_STORE, $storeId);
        return filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]) ?: 20;
    }

    public function isEnabled(?int $storeId = null): bool
    {
        return $this->config->isSetFlag(self::GROUP . 'enabled', ScopeInterface::SCOPE_STORE, $storeId);
    }
}
