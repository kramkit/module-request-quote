<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Checkout\Inventory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventoryCatalogApi\Model\GetSkusByProductIdsInterface;
use Magento\InventorySales\Model\ReservationExecutionInterface;
use KramKit\RequestQuote\Model\Checkout\InventoryLock;
use Magento\InventorySalesApi\Model\StockByWebsiteIdResolverInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class CheckoutInventoryTest extends TestCase
{
    #[DataProvider('outcomes')]
    public function testReleasesOnlyAcquiredLocksAcrossSubmissionOutcomes(string $outcome, array $expected, bool $native = true): void
    {
        $skus = $this->createMock(GetSkusByProductIdsInterface::class);
        $skus->expects(self::once())->method('execute')->with([3, 4])->willReturn([3 => 'Z', 4 => 'A']);
        $reservation = $this->createStub(ReservationExecutionInterface::class);
        $reservation->method('isDeferred')->willReturn(true);
        $stock = $this->createStub(StockInterface::class);
        $stock->method('getStockId')->willReturn(8);
        $stocks = $this->createMock(StockByWebsiteIdResolverInterface::class);
        $stocks->expects(self::once())->method('execute')->with(2)->willReturn($stock);
        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn(2);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getStore')->with(1)->willReturn($store);
        $locks = $this->createMock(InventoryLock::class);
        $locks->method('isNative')->willReturn($native);
        $events = [];
        $locks->expects($outcome === 'busy' ? self::never() : self::once())->method('refresh')
            ->with($native ? ['Z', 'A'] : ['A', 'Z'], 8);
        $locks->expects(self::exactly(2))->method('execute')->willReturnCallback(
            static function (string $sku, int $stock) use (&$events, $outcome): bool {
                $events[] = "+$stock$sku";
                return $outcome !== 'busy' || $sku !== 'A';
            }
        );
        $locks->method('release')->willReturnCallback(
            static function (string $sku, int $stock) use (&$events): bool {
                $events[] = "-$stock$sku";
                return true;
            }
        );
        $inventory = new Inventory($skus, $reservation, $stocks, $stores, $locks, new NullLogger());
        $items = [
            ['product_id' => 3, 'selection' => '{"child":{"id":4}}'],
            ['product_id' => 3, 'selection' => null],
        ];
        if ($outcome === 'busy') {
            $this->expectException(LocalizedException::class);
        } elseif ($outcome === 'failed') {
            $this->expectException(\RuntimeException::class);
        }
        try {
            $result = $inventory->protect(1, $items, static function () use (&$events, $outcome): array {
                $events[] = 'submit';
                if ($outcome === 'failed') {
                    throw new \RuntimeException('Rollback');
                }
                return ['id' => 42];
            });
            self::assertSame(['id' => 42], $result);
        } finally {
            self::assertSame($expected, $events);
        }
    }

    public static function outcomes(): array
    {
        $all = ['+8Z', '+8A', 'submit', '-8A', '-8Z'];
        return [
            ['success', $all],
            ['failed', $all],
            ['busy', ['+8Z', '+8A', '-8Z']],
            ['success', ['+8A', '+8Z', 'submit', '-8Z', '-8A'], false],
        ];
    }

    public function testRemovedProductReportsOfferAvailabilityInsteadOfAMissingRequest(): void
    {
        $skus = $this->createStub(GetSkusByProductIdsInterface::class);
        $skus->method('execute')->willThrowException(new NoSuchEntityException(__('Product deleted.')));
        $reservations = $this->createStub(ReservationExecutionInterface::class);
        $reservations->method('isDeferred')->willReturn(true);
        $locks = $this->createMock(InventoryLock::class);
        $locks->expects(self::never())->method('execute');
        $inventory = new Inventory(
            $skus,
            $reservations,
            $this->createStub(StockByWebsiteIdResolverInterface::class),
            $this->createStub(StoreManagerInterface::class),
            $locks,
            new NullLogger()
        );
        $this->expectExceptionObject(new LocalizedException(__('A quoted product is no longer available.')));

        $inventory->protect(1, [['product_id' => 3, 'selection' => null]], self::fail(...));
    }
}
