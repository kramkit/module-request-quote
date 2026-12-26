<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model;

use KramKit\RequestQuote\Model\Checkout\Selection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Store\Model\StoreManagerInterface;

class CartSnapshot
{
    public function __construct(
        private readonly Access $access,
        private readonly CartRepositoryInterface $carts,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /** Capture the visible lines and the native selections needed to reconstruct them. */
    public function preview(): array
    {
        $scope = $this->access->buyer();
        $website = $this->stores->getWebsite($this->stores->getStore()->getWebsiteId());
        $sharedStores = array_map('intval', $website->getStoreIds());
        try {
            /** @var Quote $cart */
            $cart = $this->carts->getActiveForCustomer($scope['customer_id'], $sharedStores);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('Add items to your cart to request a quote.'));
        }
        $currency = (string)$cart->getQuoteCurrencyCode();
        if ((int)$cart->getCustomerId() !== $scope['customer_id']
            || !in_array((int)$cart->getStoreId(), $sharedStores, true)
            || !$cart->getIsActive() || $cart->getCustomerIsGuest() || !preg_match('/^[A-Z]{3}$/D', $currency)
            || $currency !== $this->stores->getStore()->getCurrentCurrencyCode()
        ) {
            throw new LocalizedException(__('Refresh your cart in the current store before requesting a quote.'));
        }
        $items = $this->cartItems($cart);
        $payload = [$scope, (int)$cart->getId(), $currency, $items];
        return [
            'currency' => $currency,
            'items' => array_values($items),
            'fingerprint' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
        ];
    }

    /** @return array<int, array> Request lines keyed by their original cart item IDs. */
    public function cartItems(Quote $cart): array
    {
        $lines = array_filter(
            $cart->getAllVisibleItems(),
            static fn (Item $line): bool => (int)$line->getData('kramkit_gift_id') <= 0
                && (int)$line->getOptionByCode('kramkit_gift')?->getValue() <= 0
        );
        if (!$lines || count($lines) > 100 || $cart->getHasError()) {
            throw new LocalizedException(__('Review your cart. A request needs 1 to 100 valid cart items.'));
        }

        $items = [];
        foreach ($lines as $line) {
            $items[(int)$line->getId()] = $this->line($line);
        }
        ksort($items, SORT_NUMERIC);
        return $items;
    }

    public function line(Item $item, bool $persisted = true): array
    {
        $qty = (string)$item->getQty();
        if (($persisted && !$item->getId()) || !$item->getProductId() || $item->getHasError()
            || !preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D', $qty) || bccomp($qty, '0', 4) <= 0
            || (string)$item->getSku() === '' || mb_strlen((string)$item->getSku()) > 255
            || (string)$item->getName() === '' || mb_strlen((string)$item->getName()) > 255
        ) {
            throw new LocalizedException(__('Review your cart items and quantities before requesting a quote.'));
        }
        if (!in_array($item->getProductType(), ['simple', 'virtual', 'configurable'], true)) {
            throw new LocalizedException(__('Quote requests support simple, virtual and configurable products.'));
        }
        $snapshot = Selection::capture($item);
        $product = $item->getProduct();
        $selection = $product->getTypeInstance()->getOrderOptions($product);
        $attributes = $selection['attributes_info'] ?? [];
        if ($item->getProductType() === 'configurable' && !$attributes) {
            throw new LocalizedException(__('Check the selected variant before requesting a quote.'));
        }
        $options = [];
        foreach (array_merge($attributes, $selection['options'] ?? []) as $option) {
            $value = $option['print_value'] ?? $option['value'] ?? null;
            if (($option['option_type'] ?? '') === 'file' || !is_scalar($value) || trim((string)$value) === '') {
                throw new LocalizedException(__('This product option cannot be included in a quote request.'));
            }
            // Native select options return escaped printable text. Text and variant options are already raw.
            if (in_array($option['option_type'] ?? '', ['drop_down', 'radio', 'checkbox', 'multiple'], true)) {
                $value = html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            $options[] = $option['label'] . ': ' . $value;
        }
        $description = implode("\n", $options);
        $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (mb_strlen($description) > 4000 || strlen($encoded) > 65535) {
            throw new LocalizedException(__('The selected product options are too long for a quote request.'));
        }
        return [
            'product_id' => (int)$item->getProductId(),
            'sku' => (string)$item->getSku(),
            'name' => (string)$item->getName(),
            'options' => $description,
            'selection' => $encoded,
            'qty' => bcadd($qty, '0', 4),
        ];
    }
}
