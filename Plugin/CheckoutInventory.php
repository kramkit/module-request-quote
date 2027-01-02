<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Plugin;

use KramKit\RequestQuote\Model\Checkout\Inventory;
use KramKit\RequestQuote\Model\Config;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Store\Model\StoreManagerInterface;

/** Older Inventory Sales versions have no lock around synchronous storefront orders. */
class CheckoutInventory
{
    public function __construct(
        private readonly Inventory $inventory,
        private readonly CartRepositoryInterface $carts,
        private readonly Config $config,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function aroundPlaceOrder(
        CartManagementInterface $subject,
        callable $proceed,
        $cartId,
        ?PaymentInterface $paymentMethod = null
    ) {
        $place = static fn() => $proceed($cartId, $paymentMethod);
        if (!$this->inventory->requiresCheckoutGuard() || !$this->offersEnabled()) {
            return $place();
        }
        $cart = $this->carts->getActive($cartId);
        $ids = [];
        foreach ($cart->getAllItems() as $item) {
            $ids[] = (int)$item->getProductId();
        }
        return $ids ? $this->inventory->synchronize((int)$cart->getStoreId(), $ids, $place) : $place();
    }

    private function offersEnabled(): bool
    {
        // A different store view can sell the same stock even if this view does not offer quotes.
        foreach ($this->stores->getStores() as $store) {
            if ($this->config->checkoutEnabled((int)$store->getId())) {
                return true;
            }
        }
        return false;
    }
}
