<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model;

use Magento\Backend\Model\Auth\Session as AdminSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Access
{
    public function __construct(
        private readonly CustomerSession $customer,
        private readonly AdminSession $admin,
        private readonly AuthorizationInterface $authorization,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config
    ) {
    }

    /** @return array{store_id:int,customer_id:int} */
    public function buyer(): array
    {
        if (!$this->customer->isLoggedIn() || !$this->customer->getCustomerId()) {
            throw new AuthorizationException(__('Sign in to manage quote requests.'));
        }
        $storeId = (int)$this->stores->getStore()->getId();
        $this->requireEnabled($storeId);
        return ['store_id' => $storeId, 'customer_id' => (int)$this->customer->getCustomerId()];
    }

    public function seller(bool $manage = false): int
    {
        if (!$this->admin->isLoggedIn() || !$this->authorization->isAllowed('KramKit_RequestQuote::view')
            || ($manage && !$this->authorization->isAllowed('KramKit_RequestQuote::manage'))
        ) {
            throw new AuthorizationException(__('You do not have permission to perform this action.'));
        }
        return (int)$this->admin->getUser()->getId();
    }

    public function initiator(): int
    {
        $id = $this->seller(true);
        if (!$id || !$this->authorization->isAllowed('KramKit_RequestQuote::initiate')
            || !$this->authorization->isAllowed('Magento_Customer::manage')
        ) {
            throw new AuthorizationException(__('You do not have permission to initiate customer offers.'));
        }
        return $id;
    }

    /** Only staff who may prepare exceptions can discover the private approval queue. */
    public function approvalStores(array $storeIds): array
    {
        if (!$this->authorization->isAllowed('KramKit_RequestQuote::view_margin')
            || !$this->authorization->isAllowed('KramKit_RequestQuote::manage')
        ) {
            return [];
        }
        return array_values(array_filter($storeIds, fn (int $id): bool =>
            $this->config->isEnabled($id) && $this->config->independentApproval($id)));
    }

    public function requireEnabled(int $storeId): void
    {
        if (!$this->config->isEnabled($storeId)) {
            throw new LocalizedException(__('Quote requests are unavailable for this store view.'));
        }
    }
}
