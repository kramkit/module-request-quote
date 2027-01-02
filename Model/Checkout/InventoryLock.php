<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Checkout;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\InventoryReservations\Model\GetReservationsQuantity\CacheStorage;
use Magento\InventoryReservationsApi\Model\GetReservationsQuantityInterface;
use Magento\InventorySales\Model\ResourceModel\AcquireInventoryLock;

/** Resolve the optional platform lock only on installations that ship it. */
class InventoryLock
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ObjectManagerInterface $objects
    ) {
    }

    public function isNative(): bool
    {
        return class_exists(AcquireInventoryLock::class);
    }

    public function execute(string $sku, int $stockId): bool
    {
        if ($this->isNative()) {
            return $this->objects->get(AcquireInventoryLock::class)->execute($sku, $stockId);
        }
        return (bool)$this->resource->getConnection()->fetchOne(
            'SELECT GET_LOCK(?, 10)',
            [$this->key($sku, $stockId)]
        );
    }

    public function release(string $sku, int $stockId): bool
    {
        if ($this->isNative()) {
            return $this->objects->get(AcquireInventoryLock::class)->release($sku, $stockId);
        }
        return (bool)$this->resource->getConnection()->fetchOne(
            'SELECT RELEASE_LOCK(?)',
            [$this->key($sku, $stockId)]
        );
    }

    /** Cart loading and offer review can prime reservation reads before a competing checkout commits. */
    public function refresh(array $skus, int $stockId): void
    {
        if (class_exists(CacheStorage::class)) {
            $cache = $this->objects->get(CacheStorage::class);
            foreach ($skus as $sku) {
                $cache->delete($sku, $stockId);
            }
            return;
        }
        // Inventory Reservations 1.2.4 keeps these values on the area-specific reader.
        $reader = $this->objects->get(GetReservationsQuantityInterface::class);
        if ($reader instanceof ResetAfterRequestInterface) {
            $reader->_resetState();
        }
    }

    private function key(string $sku, int $stockId): string
    {
        // MySQL limits advisory lock names to 64 characters. Include the installation's table prefix.
        $table = $this->resource->getSchemaName('default') . '.' . $this->resource->getTableName('inventory_reservation');
        return 'rfq:' . substr(hash('sha256', $table . ':' . $stockId . ':' . $sku), 0, 60);
    }
}
