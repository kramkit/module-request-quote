<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Reporting;

use KramKit\RequestQuote\Model\Config;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

/** Share only aggregate figures. Customer details, live queues and staff assignments stay out of cache. */
class SummaryCache
{
    private const TAG = 'KRAMKIT_RFQ_REPORT';

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly LockManagerInterface $locks,
        private readonly Config $config,
        private readonly LoggerInterface $logger
    ) {
    }

    public function resolve(int $days, string $scope, bool $refresh, callable $calculate): array
    {
        $ttl = $this->config->reportLifetime();
        if ($ttl === 0) {
            return $calculate();
        }
        $id = self::TAG . '_V1_' . $days . '_' . hash('sha256', $scope . ':' . $ttl);
        $previous = $this->read($id, $ttl);
        if (!$refresh && $previous !== null) {
            return $previous;
        }

        // Avoid a second expensive rollup while another administrator is calculating this period.
        $lock = 'kramkit_rfq_report_' . $days;
        try {
            $locked = $this->locks->lock($lock, 0);
        } catch (\Exception $exception) {
            $this->logger->warning('Quote report lock unavailable.', ['type' => $exception::class]);
            return $calculate();
        }
        if (!$locked) {
            return ['busy' => true] + ($previous ?? ['rows' => []]);
        }
        try {
            $current = $this->read($id, $ttl);
            if ($current !== null && (!$refresh || $current !== $previous)) {
                return $current;
            }
            $summary = $calculate();
            try {
                $this->cache->save(json_encode($summary, JSON_THROW_ON_ERROR), $id, [self::TAG], $ttl);
            } catch (\Exception $exception) {
                $this->logger->warning('Quote report cache write failed.', ['type' => $exception::class]);
            }
            return $summary;
        } finally {
            try {
                $this->locks->unlock($lock);
            } catch (\Exception $exception) {
                $this->logger->warning('Quote report lock release failed.', ['type' => $exception::class]);
            }
        }
    }

    private function read(string $id, int $ttl): ?array
    {
        try {
            $value = $this->cache->load($id);
            if (!is_string($value) || $value === '') {
                return null;
            }
            $data = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
            $now = time();
            if (is_array($data) && is_int($data['generated_at'] ?? null)
                && $data['generated_at'] <= $now && $data['generated_at'] > $now - $ttl
                && is_string($data['since'] ?? null) && is_array($data['rows'] ?? null)
            ) {
                return $data;
            }
        } catch (\Exception $exception) {
            $this->logger->warning('Quote report cache read failed.', ['type' => $exception::class]);
        }
        return null;
    }
}
