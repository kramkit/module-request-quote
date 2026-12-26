<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Api;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Config;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

class TokenAccess extends Access
{
    public function __construct(
        private readonly UserContextInterface $users,
        private readonly CustomerRepositoryInterface $customers,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config
    ) {
    }

    public function buyer(): array
    {
        $customerId = (int)$this->users->getUserId();
        if ($this->users->getUserType() !== UserContextInterface::USER_TYPE_CUSTOMER || $customerId < 1) {
            throw $this->denied();
        }
        $store = $this->stores->getStore();
        $storeId = (int)$store->getId();
        $websiteId = (int)$store->getWebsiteId();
        if ($storeId < 1 || $websiteId < 1 || !$store->getIsActive()) {
            throw $this->denied();
        }
        try {
            $customer = $this->customers->getById($customerId);
        } catch (NoSuchEntityException) {
            throw $this->denied();
        }
        if ((int)$customer->getWebsiteId() !== $websiteId) {
            throw $this->denied();
        }

        $this->requireEnabled($storeId);
        return ['store_id' => $storeId, 'customer_id' => $customerId];
    }

    public function seller(bool $manage = false): int
    {
        throw new AuthorizationException(__('You do not have permission to perform this action.'));
    }

    public function requireEnabled(int $storeId): void
    {
        if (!$this->config->isEnabled($storeId)) {
            throw new LocalizedException(__('Quote requests are unavailable for this store view.'));
        }
    }

    private function denied(): AuthorizationException
    {
        return new AuthorizationException(__('Sign in to manage quote requests in this store view.'));
    }
}
