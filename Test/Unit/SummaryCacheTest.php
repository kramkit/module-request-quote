<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Reporting\SummaryCache;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SummaryCacheTest extends TestCase
{
    private CacheInterface&Stub $cache;
    private LockManagerInterface&Stub $lock;
    private array $storage = [];
    private array $calls = [];
    private bool $busy = false;
    private int $calculations = 0;

    protected function setUp(): void
    {
        $this->cache = $this->createStub(CacheInterface::class);
        $this->cache->method('load')->willReturnCallback(function ($id) {
            $this->calls[] = 'read';
            return $this->storage[$id] ?? false;
        });
        $this->cache->method('save')->willReturnCallback(function ($text, $id, $tags, $ttl) {
            self::assertSame(120, $ttl);
            $this->calls[] = 'save';
            $this->storage[$id] = $text;
            return true;
        });
        $this->lock = $this->createStub(LockManagerInterface::class);
        $this->lock->method('lock')->willReturnCallback(function ($name, $timeout) {
            self::assertSame(0, $timeout);
            $this->calls[] = 'lock';
            return !$this->busy;
        });
        $this->lock->method('unlock')->willReturnCallback(function () {
            $this->calls[] = 'unlock';
            return true;
        });
    }

    private function service(int $ttl = 120): SummaryCache
    {
        $config = $this->createStub(Config::class);
        $config->method('reportLifetime')->willReturn($ttl);
        return new SummaryCache($this->cache, $this->lock, $config, new NullLogger());
    }

    private function calculate(): array
    {
        return ['rows' => [['orders' => ++$this->calculations]], 'since' => '2026-02-01', 'generated_at' => time()];
    }

    public function testCacheHitSkipsLockAndRefreshReplacesOnlyThisScope(): void
    {
        $service = $this->service();
        $first = $service->resolve(7, '24', false, $this->calculate(...));
        self::assertSame(['read', 'lock', 'read', 'save', 'unlock'], $this->calls);
        $this->calls = [];
        self::assertSame($first, $service->resolve(7, '24', false, $this->calculate(...)));
        self::assertSame(['read'], $this->calls);
        $other = $service->resolve(30, '24', false, $this->calculate(...));
        self::assertNotSame($first, $other);
        self::assertNotSame($first, $service->resolve(7, '36', false, $this->calculate(...)));
        self::assertNotSame($first, $service->resolve(7, '24', true, $this->calculate(...)));
        self::assertSame($other, $service->resolve(30, '24', false, $this->calculate(...)));
        self::assertSame(4, $this->calculations);
    }

    public function testExpiredFutureOrCorruptEntriesRecalculate(): void
    {
        $service = $this->service();
        $first = $service->resolve(90, '24', false, $this->calculate(...));
        $id = array_key_first($this->storage);
        foreach ([time() - 121, time() + 60, null] as $stamp) {
            $first['generated_at'] = $stamp;
            $this->storage[$id] = $stamp === null ? '{' : json_encode($first);
            $service->resolve(90, '24', false, $this->calculate(...));
        }
        self::assertSame(4, $this->calculations);
    }

    public function testBusyCalculationDoesNotQueueAnotherOrUnlockItsOwner(): void
    {
        $service = $this->service();
        $first = $service->resolve(7, '24', false, $this->calculate(...));
        $this->calls = [];
        $this->busy = true;
        self::assertSame(['busy' => true, 'rows' => []], $service->resolve(30, '24', false, $this->calculate(...)));
        self::assertSame(['busy' => true] + $first, $service->resolve(7, '24', true, $this->calculate(...)));
        self::assertSame(1, $this->calculations);
        self::assertSame(['read', 'lock', 'read', 'lock'], $this->calls);
    }

    public function testDisabledCacheSkipsAllBackendAccess(): void
    {
        $service = $this->service(0);
        $service->resolve(30, '24', false, $this->calculate(...));
        $service->resolve(30, '24', false, $this->calculate(...));
        self::assertSame(2, $this->calculations);
        self::assertSame([], $this->calls);
    }

    public function testFailedRollupIsReleasedAndNeverCached(): void
    {
        try {
            $this->service()->resolve(90, '24', false, static fn() => throw new \RuntimeException('Unavailable'));
            self::fail('The query error must be observable.');
        } catch (\RuntimeException $failure) {
            self::assertSame('Unavailable', $failure->getMessage());
        }
        self::assertSame(['read', 'lock', 'read', 'unlock'], $this->calls);
        self::assertSame([], $this->storage);
    }
}
