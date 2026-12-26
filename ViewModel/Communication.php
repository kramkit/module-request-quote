<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\ViewModel;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Guest\Identity;
use KramKit\RequestQuote\Model\Reminder\Preference;
use KramKit\RequestQuote\Model\Reminder\Settings;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

class Communication implements ArgumentInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly Settings $settings,
        private readonly Access $access,
        private readonly Identity $identity,
        private readonly Preference $preference,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function guestEnabled(): bool
    {
        return $this->config->guestEnabled((int)$this->stores->getStore()->getId());
    }

    public function reminders(bool $guest): ?bool
    {
        $store = (int)$this->stores->getStore()->getId();
        if (!$this->settings->enabled($store)) {
            return null;
        }
        if ($guest) {
            return $this->guestEnabled() && $this->identity->isVerified()
                ? $this->preference->guestEnabled($this->identity->scope()['guest_id'], $store) : null;
        }
        return $this->preference->isEnabled($this->access->buyer()['customer_id'], $store);
    }
}
