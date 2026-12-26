<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Checkout;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\CatalogInventory\Api\StockStateInterface;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;

class Lines
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly StockStateInterface $stock
    ) {
    }

    /** The caller owns the dedicated quote and must discard it if reconstruction fails. */
    public function add(Quote $quote, array $items): void
    {
        $this->populate($quote, $items, []);
    }

    /** @param array<int, Product> $products Freshly loaded, optionless products for an Admin offer only. */
    public function addStandalone(Quote $quote, array $items, array $products): void
    {
        foreach ($items as $item) {
            if (!isset($products[$item['product_id']]) || $item['selection'] !== null) {
                throw $this->changed($item['sku']);
            }
        }
        $this->populate($quote, $items, $products);
    }

    private function populate(Quote $quote, array $items, array $products): void
    {
        if (!$items || count($items) > 100 || $quote->getId() || count($quote->getItemsCollection())
            || !$quote->getCustomerId() || $quote->getCustomerIsGuest() || $quote->getIsSuperMode()
            || $quote->getIgnoreOldQty() || $quote->getIsMultiShipping()
        ) {
            throw new LocalizedException(__('The quote items could not be prepared for checkout.'));
        }
        $storeId = (int)$quote->getStoreId();
        $websiteId = (int)$quote->getStore()->getWebsiteId();
        $groupId = (int)$quote->getCustomerGroupId();
        if (!$storeId || !$websiteId) {
            throw new LocalizedException(__('Select the original store before checking out this quote.'));
        }

        $visible = [];
        $ids = [];
        $quantities = [];
        foreach ($items as $item) {
            $sku = (string)($item['sku'] ?? '');
            $id = (int)($item['item_id'] ?? 0);
            $productId = (int)($item['product_id'] ?? 0);
            $qty = $this->decimal($item['qty'] ?? null);
            $price = $this->decimal($item['unit_price'] ?? null);
            if ($id < 1 || $productId < 1 || isset($ids[$id]) || $sku === '' || $qty === null || $price === null
                || !is_string($item['options'] ?? null)
            ) {
                throw new LocalizedException(__('The accepted quote contains invalid item data.'));
            }
            $ids[$id] = true;

            $product = clone $this->product(
                $productId, $storeId, $websiteId, $groupId, $sku, true, $products[$productId] ?? null
            );
            $selection = Selection::restore($item['selection'] ?? null, $product, $item['options']);
            $stockId = $this->stockProductId($selection, $product, $storeId, $websiteId, $groupId, $sku);
            $summaryQty = $quantities[$stockId] = bcadd($quantities[$stockId] ?? '0', $qty, 4);
            $this->checkStock($stockId, $websiteId, $qty, $summaryQty, $sku);

            $line = $quote->addProduct($product, Selection::buyRequest($selection, (float)$qty));
            if (!$line instanceof Item || $quote->getHasError() || isset($visible[spl_object_id($line)])) {
                throw $this->changed($sku);
            }
            $visible[spl_object_id($line)] = [$line, $selection, $productId, $sku, $qty, $price, $id];
        }

        $expectedItems = [];
        foreach ($visible as [$line, $selection, $productId, $sku, $qty]) {
            if ($line->getHasError() || $line->isDeleted() || $line->getParentItem() || $line->getParentItemId()
                || $line->isChildrenCalculated() || (int)$line->getProductId() !== $productId || $line->getSku() !== $sku
                || $this->decimal($line->getQty()) !== $qty || Selection::capture($line) !== $selection
            ) {
                throw $this->changed($sku);
            }
            $expectedItems[] = $line;
            foreach ($line->getChildren() ?? [] as $child) {
                if ($child->isDeleted() || $child->getParentItem() !== $line
                    || $this->decimal($child->getQty()) !== '1.0000'
                ) {
                    throw $this->changed($sku);
                }
                $expectedItems[] = $child;
            }
        }
        $visibleItems = $quote->getAllVisibleItems();
        $allItems = $quote->getAllItems();
        if (count($visibleItems) !== count($visible) || count($allItems) !== count($expectedItems)
            || count($quote->getItemsCollection()) !== count($expectedItems)
            || array_diff(array_keys($visible), array_map('spl_object_id', $visibleItems))
            || array_diff(array_map('spl_object_id', $expectedItems), array_map('spl_object_id', $allItems))
        ) {
            throw new LocalizedException(__('The quote items changed while preparing checkout.'));
        }

        foreach ($expectedItems as $line) {
            $line->setNoDiscount(true);
        }
        foreach ($visible as [$line, , , , , $price, $id]) {
            $line->setCustomPrice((float)$price);
            $line->setOriginalCustomPrice((float)$price);
            $line->setData('kramkit_rfq_item_id', $id);
        }
    }

    private function product(
        int $id,
        int $storeId,
        int $websiteId,
        int $groupId,
        string $sku,
        bool $visible = false,
        ?Product $loaded = null
    ): Product {
        try {
            $product = $loaded ?? $this->products->getById($id, false, $storeId, true);
        } catch (NoSuchEntityException) {
            throw $this->changed($sku);
        }
        if (!$product instanceof Product || (int)$product->getId() !== $id || (int)$product->getStoreId() !== $storeId
            || (int)$product->getStatus() !== Status::STATUS_ENABLED || $product->getSkipCheckRequiredOption()
            || !in_array($websiteId, array_map('intval', $product->getWebsiteIds()), true)
            || ($visible && !in_array((int)$product->getVisibility(), [
                Visibility::VISIBILITY_IN_CATALOG, Visibility::VISIBILITY_IN_SEARCH, Visibility::VISIBILITY_BOTH,
            ], true))
        ) {
            throw $this->changed($sku);
        }
        $product->setCustomerGroupId($groupId);
        if (!$product->isSalable()) {
            throw $this->changed($sku);
        }
        return $product;
    }

    private function stockProductId(
        array $selection,
        Product $product,
        int $storeId,
        int $websiteId,
        int $groupId,
        string $sku
    ): int {
        $selected = $selection['child'];
        if ($selected === null) {
            return (int)$product->getId();
        }
        $type = $product->getTypeInstance();
        if (!$type instanceof Configurable) {
            throw $this->changed($sku);
        }
        $attributeIds = [];
        foreach ($type->getConfigurableAttributes($product) as $attribute) {
            $attributeIds[] = (int)$attribute->getData('attribute_id');
        }
        sort($attributeIds, SORT_NUMERIC);
        $attributes = $selection['super_attribute'];
        if ($attributeIds !== array_keys($attributes)) {
            throw $this->changed($sku);
        }
        $resolved = $type->getProductByAttributes($attributes, $product);
        if (!$resolved instanceof Product || (int)$resolved->getId() !== $selected['id']) {
            throw $this->changed($sku);
        }
        $variant = $this->product($selected['id'], $storeId, $websiteId, $groupId, $sku);
        if ($variant->getTypeId() !== $selected['type'] || $variant->getSku() !== $selected['sku']
            || (bool)$variant->getIsVirtual() !== $selection['virtual']
        ) {
            throw $this->changed($sku);
        }
        return $selected['id'];
    }

    private function checkStock(int $id, int $websiteId, string $qty, string $summaryQty, string $sku): void
    {
        // Magento Inventory Sales plugs into this check and uses the website stock and its reservations.
        $result = $this->stock->checkQuoteItemQty($id, (float)$qty, (float)$summaryQty, 0.0, $websiteId);
        if (!$result instanceof DataObject || $result->getHasError() || $result->getItemUseOldQty()
            || $result->getHasQtyOptionUpdate()
        ) {
            throw new LocalizedException(__('The quoted quantity for item %1 is unavailable.', $sku));
        }
    }

    private function decimal(mixed $value): ?string
    {
        if ((!is_string($value) && !is_int($value) && !is_float($value))
            || !preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D', (string)$value) || bccomp((string)$value, '0', 4) <= 0
        ) {
            return null;
        }
        return bcadd((string)$value, '0', 4);
    }

    private function changed(string $sku): LocalizedException
    {
        return new LocalizedException(__('Item %1 is unavailable or has changed. Request an updated quote.', $sku));
    }
}
