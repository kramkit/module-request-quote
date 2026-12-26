<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Plugin;

use KramKit\RequestQuote\Model\Checkout\Lines;
use Magento\InventoryReservationsApi\Model\GetReservationsQuantityInterface;
use Magento\InventorySalesApi\Model\GetProductAvailableQtyInterface;
use Magento\InventorySalesApi\Model\GetStockItemDataInterface;
use Magento\Quote\Model\Quote;
use WeakMap;

/** Reuse the same stock facts within one read-only Admin reconstruction, never the salability decision. */
class SalesInventory
{
    private ?WeakMap $reads = null;
    private array $skus = [];

    public function aroundAddStandalone(
        Lines $subject,
        callable $proceed,
        Quote $quote,
        array $items,
        array $products
    ): void {
        $previous = $this->reads;
        $previousSkus = $this->skus;
        $this->reads = new WeakMap();
        $this->skus = array_fill_keys(array_column($items, 'sku'), true);
        try {
            $proceed($quote, $items, $products);
        } finally {
            $this->reads = $previous;
            $this->skus = $previousSkus;
        }
    }

    public function aroundExecute(
        GetProductAvailableQtyInterface|GetReservationsQuantityInterface|GetStockItemDataInterface $subject,
        callable $proceed,
        string $sku,
        int $stockId
    ): array|float|null {
        if ($this->reads === null || !isset($this->skus[$sku])) {
            return $proceed($sku, $stockId);
        }

        // Keep missing source data distinct from zero available units and from a cache miss.
        $key = $stockId . ':' . $sku;
        $this->reads[$subject] ??= [];
        if (!array_key_exists($key, $this->reads[$subject])) {
            $this->reads[$subject][$key] = $proceed($sku, $stockId);
        }
        return $this->reads[$subject][$key];
    }
}
