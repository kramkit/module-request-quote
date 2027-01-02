<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Checkout;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\InventoryCatalogApi\Model\GetSkusByProductIdsInterface;
use Magento\InventorySales\Model\ReservationExecutionInterface;
use Magento\InventorySalesApi\Model\StockByWebsiteIdResolverInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/** Coordinate an inactive quote's synchronous submission with ordinary Magento checkout. */
class Inventory
{
    public function __construct(
        private readonly GetSkusByProductIdsInterface $skus,
        private readonly ReservationExecutionInterface $reservations,
        private readonly StockByWebsiteIdResolverInterface $stocks,
        private readonly StoreManagerInterface $stores,
        private readonly InventoryLock $locks,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Acquire before opening the transaction so stock checks see the previous holder's commit. */
    public function protect(int $storeId, array $items, callable $submit): array
    {
        if (!$this->reservations->isDeferred()) {
            throw new LocalizedException(__('This store requires a different order reservation workflow.'));
        }
        $ids = [];
        foreach ($items as $item) {
            $ids[] = (int)$item['product_id'];
            if ($item['selection'] !== null) {
                $selection = json_decode($item['selection'], true, 16, JSON_THROW_ON_ERROR);
                if (isset($selection['child']['id'])) {
                    $ids[] = (int)$selection['child']['id'];
                }
            }
        }
        return $this->synchronize($storeId, $ids, $submit);
    }

    public function requiresCheckoutGuard(): bool
    {
        return !$this->locks->isNative() && $this->reservations->isDeferred();
    }

    public function synchronize(int $storeId, array $ids, callable $submit): mixed
    {
        $ids = array_values(array_unique($ids));
        if (!$ids) {
            throw new LocalizedException(__('A quoted product is no longer available.'));
        }
        try {
            $skus = $this->skus->execute($ids);
        } catch (NoSuchEntityException $exception) {
            throw new LocalizedException(__('A quoted product is no longer available.'), $exception);
        }
        if (count($skus) !== count($ids)) {
            throw new LocalizedException(__('A quoted product is no longer available.'));
        }
        $website = (int)$this->stores->getStore($storeId)->getWebsiteId();
        $stock = (int)$this->stocks->execute($website)->getStockId();
        // Keep the platform lookup order for native locks. Older installations use a common order across carts.
        if (!$this->locks->isNative()) {
            sort($skus, SORT_STRING);
        }
        $held = [];
        try {
            foreach ($skus as $sku) {
                if (!$this->locks->execute($sku, $stock)) {
                    throw new LocalizedException(__('The items are being updated. Please try again.'));
                }
                $held[] = $sku;
            }
            $this->locks->refresh($held, $stock);
            return $submit();
        } finally {
            foreach (array_reverse($held) as $sku) {
                try {
                    if ($this->locks->release($sku, $stock)) {
                        continue;
                    }
                } catch (\Throwable) {
                    // Continue releasing the remaining locks even if one release failed.
                }
                $this->logger->error('Could not release a quote inventory lock.', ['stock_id' => $stock]);
            }
        }
    }
}
