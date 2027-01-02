<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Checkout\Lines;
use KramKit\RequestQuote\Plugin\SalesInventory;
use Magento\InventoryReservationsApi\Model\GetReservationsQuantityInterface;
use Magento\InventorySalesApi\Model\GetProductAvailableQtyInterface;
use Magento\InventorySalesApi\Model\GetStockItemDataInterface;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SalesInventoryTest extends TestCase
{
    /** Inventory Sales API on 2.4.8 does not expose the separate available-quantity reader. */
    private function quantityReader(): string
    {
        return interface_exists(GetProductAvailableQtyInterface::class)
            ? GetProductAvailableQtyInterface::class
            : GetReservationsQuantityInterface::class;
    }

    public function testKeepsReadsSeparateBySkuStockAndService(): void
    {
        $plugin = new SalesInventory();
        $available = $this->createMock($this->quantityReader());
        $available->expects(self::exactly(3))->method('execute')->willReturnMap([
            ['SKU-A', 1, 1.0],
            ['SKU-A', 2, 0.0],
            ['12345', 1, 2.5],
        ]);
        $otherAvailable = $this->createMock($this->quantityReader());
        $otherAvailable->expects(self::once())->method('execute')->with('SKU-A', 1)->willReturn(5.0);
        $reservations = $this->createMock(GetReservationsQuantityInterface::class);
        $reservations->expects(self::once())->method('execute')->with('SKU-A', 1)->willReturn(-1.0);
        $stock = $this->createMock(GetStockItemDataInterface::class);
        $stockData = ['quantity' => 3.0, 'is_salable' => 1];
        $stock->expects(self::exactly(2))->method('execute')->willReturnMap([
            ['SKU-A', 1, $stockData],
            ['SKU-A', 2, null],
        ]);

        $this->within($plugin, ['SKU-A', '12345'], static function () use (
            $plugin,
            $available,
            $otherAvailable,
            $reservations,
            $stock,
            $stockData
        ): void {
            $reads = [
                [$available, 'SKU-A', 1, 1.0],
                [$available, 'SKU-A', 2, 0.0],
                [$available, '12345', 1, 2.5],
                [$otherAvailable, 'SKU-A', 1, 5.0],
                [$reservations, 'SKU-A', 1, -1.0],
                [$stock, 'SKU-A', 1, $stockData],
                [$stock, 'SKU-A', 2, null],
            ];
            for ($pass = 0; $pass < 2; $pass++) {
                foreach ($reads as [$service, $sku, $stockId, $expected]) {
                    self::assertSame($expected, $plugin->aroundExecute($service, $service->execute(...), $sku, $stockId));
                }
            }
        });
    }

    public function testUnlistedSkusAndReadsOutsideEachScopeStayFresh(): void
    {
        $plugin = new SalesInventory();
        $read = $this->inventoryReader($plugin);
        self::assertSame(1.0, $read('SKU-A'));
        self::assertSame(2.0, $read('SKU-A'));

        $this->within($plugin, ['SKU-A'], static function () use ($read): void {
            self::assertSame(3.0, $read('SKU-A'));
            self::assertSame(3.0, $read('SKU-A'));
            self::assertSame(4.0, $read('sku-a'));
            self::assertSame(5.0, $read('sku-a'));
        });
        self::assertSame(6.0, $read('SKU-A'));

        $this->within($plugin, ['SKU-A'], static function () use ($read): void {
            self::assertSame(7.0, $read('SKU-A'));
            self::assertSame(7.0, $read('SKU-A'));
        });
        self::assertSame(8.0, $read('SKU-A'));
        self::assertSame(9.0, $read('SKU-A'));
    }

    public function testNestedScopesRestoreTheOuterCacheAndExceptionsClearTheirScope(): void
    {
        $plugin = new SalesInventory();
        $read = $this->inventoryReader($plugin);
        $nestedFailure = new RuntimeException('Nested reconstruction failed.');
        $outerFailure = new RuntimeException('Offer reconstruction failed.');

        try {
            $this->within($plugin, ['SKU-A'], function () use ($plugin, $read, $nestedFailure, $outerFailure): void {
                self::assertSame(1.0, $read('SKU-A'));
                try {
                    $this->within($plugin, ['SKU-A', 'SKU-B'], static function () use ($read, $nestedFailure): void {
                        self::assertSame(2.0, $read('SKU-A'));
                        self::assertSame(2.0, $read('SKU-A'));
                        self::assertSame(3.0, $read('SKU-B'));
                        throw $nestedFailure;
                    });
                    self::fail('Expected the nested failure to propagate.');
                } catch (RuntimeException $error) {
                    self::assertSame($nestedFailure, $error);
                }
                self::assertSame(1.0, $read('SKU-A'));
                self::assertSame(4.0, $read('SKU-B'));
                self::assertSame(5.0, $read('SKU-B'));
                throw $outerFailure;
            });
            self::fail('Expected the outer failure to propagate.');
        } catch (RuntimeException $error) {
            self::assertSame($outerFailure, $error);
        }

        self::assertSame(6.0, $read('SKU-A'));
        self::assertSame(7.0, $read('SKU-A'));
    }

    public function testAReadThatThrowsCanBeRetriedInsideTheScope(): void
    {
        $plugin = new SalesInventory();
        $service = $this->createStub($this->quantityReader());
        $failure = new RuntimeException('Inventory read failed.');
        $calls = 0;
        $proceed = static function () use (&$calls, $failure): float {
            if (++$calls === 1) {
                throw $failure;
            }
            return 11.0;
        };

        $this->within($plugin, ['SKU-A'], static function () use ($plugin, $service, $proceed, $failure): void {
            try {
                $plugin->aroundExecute($service, $proceed, 'SKU-A', 1);
                self::fail('Expected the inventory read failure to propagate.');
            } catch (RuntimeException $error) {
                self::assertSame($failure, $error);
            }
            self::assertSame(11.0, $plugin->aroundExecute($service, $proceed, 'SKU-A', 1));
            self::assertSame(11.0, $plugin->aroundExecute($service, $proceed, 'SKU-A', 1));
        });
        self::assertSame(2, $calls);
    }

    private function within(SalesInventory $plugin, array $skus, callable $operation): void
    {
        $items = array_map(static fn(string $sku): array => ['sku' => $sku], $skus);
        $plugin->aroundAddStandalone($this->createStub(Lines::class), $operation, $this->createStub(Quote::class), $items, []);
    }

    private function inventoryReader(SalesInventory $plugin): callable
    {
        $service = $this->createStub($this->quantityReader());
        $calls = 0;
        $service->method('execute')->willReturnCallback(static function () use (&$calls): float {
            return (float)++$calls;
        });
        return static fn(string $sku): ?float => $plugin->aroundExecute($service, $service->execute(...), $sku, 1);
    }
}
