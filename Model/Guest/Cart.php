<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Guest;

use KramKit\RequestQuote\Model\CartSnapshot;
use Magento\Checkout\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\StoreManagerInterface;

class Cart
{
    public function __construct(
        private readonly Identity $identity,
        private readonly Session $checkout,
        private readonly CartRepositoryInterface $carts,
        private readonly CartSnapshot $snapshot,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function preview(): array
    {
        $scope = $this->identity->scope();
        $id = (int)$this->checkout->getQuoteId();
        if (!$id) {
            throw new LocalizedException(__('Add items to your cart to request a quote.'));
        }

        // Checkout Session::getQuote() can save totals and create a mask. Read the native session's ID directly.
        try {
            $cart = $this->carts->getActive($id, [$scope['store_id']]);
        } catch (NoSuchEntityException $exception) {
            throw new LocalizedException(__('Add items to your cart to request a quote.'), $exception);
        }

        if (!$cart instanceof Quote
            || (int)$cart->getId() !== $id
            || $cart->getCustomerId()
            || (int)$cart->getStoreId() !== $scope['store_id']
            || !$cart->getIsActive()
            || !$cart->getCustomerIsGuest()
            || $cart->getData('kramkit_rfq_id')
        ) {
            throw new LocalizedException(__('Refresh your cart in the current store before requesting a quote.'));
        }
        $currency = (string)$cart->getQuoteCurrencyCode();
        if (!preg_match('/^[A-Z]{3}$/D', $currency)
            || $currency !== $this->stores->getStore()->getCurrentCurrencyCode()
        ) {
            throw new LocalizedException(__('Refresh your cart in the current store before requesting a quote.'));
        }

        $items = $this->snapshot->cartItems($cart);
        return [
            'currency' => $currency,
            'items' => array_values($items),
            'fingerprint' => hash('sha256', json_encode([$scope, $id, $currency, $items], JSON_THROW_ON_ERROR)),
        ];
    }
}
