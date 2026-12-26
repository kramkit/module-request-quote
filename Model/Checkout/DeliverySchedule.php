<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Checkout;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\ScopeInterface;

class DeliverySchedule
{
    private const PATH = 'kramkit_deliverydate/general/';

    public function __construct(
        private readonly Manager $modules,
        private readonly ScopeConfigInterface $config
    ) {
    }

    /**
     * A separate offer checkout has no delivery slot draft from the shopping cart.
     * Keep the optional Delivery Date integration independent of its PHP classes.
     *
     * @param array<string, string> $rates
     * @return array<string, string>
     */
    public function available(int $storeId, array $rates): array
    {
        if (!$rates || !$this->modules->isEnabled('KramKit_DeliveryDate')
            || !$this->config->isSetFlag(self::PATH . 'enabled', ScopeInterface::SCOPE_STORE, $storeId)
            || !$this->config->isSetFlag(self::PATH . 'required', ScopeInterface::SCOPE_STORE, $storeId)
        ) {
            return $rates;
        }

        $codes = trim((string)$this->config->getValue(self::PATH . 'methods', ScopeInterface::SCOPE_STORE, $storeId));
        if ($codes === '') {
            return [];
        }
        return array_diff_key($rates, array_fill_keys(array_map('trim', explode(',', $codes)), true));
    }
}
