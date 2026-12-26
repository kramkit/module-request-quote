<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Margin;

use KramKit\RequestQuote\Model\Checkout\Selection;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Directory\Model\Currency;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

class CatalogCosts
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly ProductResource $resource,
        private readonly StoreManagerInterface $stores,
        private readonly ScopeConfigInterface $config
    ) {
    }

    /** @return array<int, string> Unit costs with the native Magento precision, keyed by request item ID. */
    public function forRequest(array $request, array $items, bool $lock = false): array
    {
        $store = $this->stores->getStore((int)$request['store_id']);
        if (!$store instanceof Store || !$store->getId()
            || !preg_match('/^[A-Z]{3}$/D', $request['currency'])
            || $request['currency'] !== $store->getBaseCurrencyCode()
        ) {
            throw new LocalizedException(__('Margin control requires a quote in the store base currency.'));
        }

        $attribute = $this->resource->getAttribute('cost');
        if (!$attribute || !$attribute->getId() || $attribute->getBackendType() !== 'decimal') {
            return [];
        }
        $table = $attribute->getBackend()->getTable();
        $storeId = (int)$store->getId();
        $websiteId = (int)$store->getWebsiteId();
        $defaultCurrency = $this->config->getValue(Currency::XML_PATH_CURRENCY_BASE);
        $costStoreIds = $attribute->isScopeGlobal() ? [] : [$storeId];
        // A default cost carries the default currency. Only inherit it when the currencies agree.
        if ($defaultCurrency === $request['currency']) {
            $costStoreIds[] = Store::DEFAULT_STORE_ID;
        }
        if (!$costStoreIds) {
            return [];
        }

        $loaded = [];
        $costProductIds = [];
        $linkField = $this->resource->getLinkField();
        foreach ($items as $item) {
            try {
                $product = $this->costProduct($item, $storeId, $websiteId, $loaded);
                $linkId = (int)$product->getData($linkField);
                if ($linkId > 0) {
                    $costProductIds[(int)$item['item_id']] = $linkId;
                }
            } catch (LocalizedException) {
                continue;
            }
        }
        if (!$costProductIds) {
            return [];
        }

        $db = $this->resource->getConnection();
        // In publication this is a current read under the RFQ transaction, with a fixed catalog lock order.
        $select = $db->select()->from($table, [$linkField, 'store_id', 'value'])
            ->where($linkField . ' IN (?)', array_unique(array_values($costProductIds)))
            ->where('attribute_id = ?', (int)$attribute->getId())
            ->where('store_id IN (?)', $costStoreIds)
            ->order([$linkField . ' ASC', 'store_id ASC'])->forUpdate($lock);
        $stored = [];
        foreach ($db->fetchAll($select) as $row) {
            $stored[(int)$row[$linkField]][(int)$row['store_id']] = $row['value'];
        }

        $costs = [];
        foreach ($costProductIds as $itemId => $linkId) {
            $values = $stored[$linkId] ?? [];
            $cost = array_key_exists($storeId, $values) ? $values[$storeId] : ($values[Store::DEFAULT_STORE_ID] ?? null);
            if (is_string($cost) && preg_match('/^[0-9]{1,14}(?:\.[0-9]{1,6})?$/D', $cost)) {
                $costs[$itemId] = bcadd($cost, '0', 6);
            }
        }
        return $costs;
    }

    private function costProduct(array $item, int $storeId, int $websiteId, array &$loaded): Product
    {
        $product = $this->load((int)$item['product_id'], $storeId, $websiteId, $loaded);
        $selection = Selection::restore($item['selection'] ?? null, $product, $item['options']);
        // Catalog custom options have no native cost. The product's cost alone can understate the line cost.
        if ($selection['options']) {
            throw $this->unavailable();
        }
        $child = $selection['child'];
        if ($child !== null) {
            $type = $product->getTypeInstance();
            if (!$type instanceof Configurable) {
                throw $this->unavailable();
            }
            $attributeIds = [];
            foreach ($type->getConfigurableAttributes($product) as $attribute) {
                $attributeIds[] = (int)$attribute->getData('attribute_id');
            }
            sort($attributeIds, SORT_NUMERIC);
            $attributes = $selection['super_attribute'];
            $variant = $attributeIds === array_keys($attributes) ? $type->getProductByAttributes($attributes, $product) : null;
            if (!$variant instanceof Product || (int)$variant->getId() !== $child['id']) {
                throw $this->unavailable();
            }
            $product = $this->load($child['id'], $storeId, $websiteId, $loaded);
            if ($product->getTypeId() !== $child['type'] || $product->getSku() !== $child['sku']) {
                throw $this->unavailable();
            }
        }
        if ($product->getSku() !== $item['sku'] || (bool)$product->getIsVirtual() !== $selection['virtual']) {
            throw $this->unavailable();
        }
        return $product;
    }

    private function load(int $id, int $storeId, int $websiteId, array &$loaded): Product
    {
        $product = $loaded[$id] ??= $this->products->getById($id, false, $storeId, true);
        if (!$product instanceof Product || (int)$product->getId() !== $id || (int)$product->getStoreId() !== $storeId
            || !in_array($websiteId, array_map('intval', $product->getWebsiteIds()), true)
        ) {
            throw $this->unavailable();
        }
        return $product;
    }

    private function unavailable(): LocalizedException
    {
        return new LocalizedException(__('A catalog cost is unavailable for this item.'));
    }
}
