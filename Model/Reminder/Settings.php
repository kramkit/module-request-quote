<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Reminder;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Settings
{
    private const GROUP = 'kramkit_requestquote/reminders/';

    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    public function enabled(int $storeId): bool
    {
        return $this->config->isSetFlag(self::GROUP . 'enabled', ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function hours(int $storeId, string $kind): int
    {
        $value = $this->config->getValue(self::GROUP . ($kind === 'buyer' ? 'buyer_hours' : 'sales_hours'), ScopeInterface::SCOPE_STORE, $storeId);
        return (int)(filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 720]]) ?: 24);
    }
}
