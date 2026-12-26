<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Cron\Reminder;

use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Notification\Mailer as NotificationMailer;
use KramKit\RequestQuote\Model\Reminder\Mailer;
use KramKit\RequestQuote\Model\Reminder\Queue;
use KramKit\RequestQuote\Model\Reminder\Settings;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Send
{
    private const LOCK = 'kramkit_requestquote_reminders';
    private const BATCH_SIZE = 20;
    private const MAX_CANDIDATES = 100;
    private const MAX_DELIVERIES = 20;
    private const TIME_BUDGET = 45_000_000_000;
    private const RECHECK_DELAY = 300;
    private const RETRY_DELAYS = [1 => 300, 2 => 900];
    private const UTC_DATETIME = 'Y-m-d H:i:s';
    private const DISCOVERY = ['offered' => 'buyer', 'submitted' => 'sales', 'countered' => 'sales'];

    public function __construct(
        private readonly Queue $queue,
        private readonly Settings $settings,
        private readonly Config $config,
        private readonly Mailer $mailer,
        private readonly NotificationMailer $notificationMailer,
        private readonly StoreManagerInterface $stores,
        private readonly LockManagerInterface $lock,
        private readonly DateTime $clock,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        if (!$this->lock->lock(self::LOCK, 0)) {
            return;
        }
        try {
            $this->process(hrtime(true) + self::TIME_BUDGET);
        } finally {
            if (!$this->lock->unlock(self::LOCK)) {
                $this->logger->warning('The quote reminder delivery lock could not be released.');
            }
        }
    }

    private function process(int $deadline): void
    {
        $groups = [[null, null]];
        foreach ($this->stores->getStores() as $store) {
            $storeId = (int)$store->getId();
            if ($this->enabled($storeId)) {
                foreach (array_keys(self::DISCOVERY) as $status) {
                    $groups[] = [$storeId, $status];
                }
            }
        }
        if (count($groups) === 1) {
            return;
        }
        // Rotate the first group each minute and take one candidate from each group per pass.
        $timestamp = $this->clock->gmtTimestamp();
        $offset = intdiv($timestamp, 60) % count($groups);
        $groups = array_merge(array_slice($groups, $offset), array_slice($groups, 0, $offset));
        $now = gmdate(self::UTC_DATETIME, $timestamp);
        $batches = [];
        $more = [];
        $examined = 0;
        $deliveries = 0;
        while ($groups !== []) {
            foreach ($groups as $index => [$storeId, $status]) {
                if ($examined >= self::MAX_CANDIDATES || $deliveries >= self::MAX_DELIVERIES || hrtime(true) >= $deadline) {
                    return;
                }
                if (!isset($batches[$index])) {
                    $batches[$index] = $storeId === null
                        ? $this->queue->retries($now, self::BATCH_SIZE)
                        : $this->queue->due($storeId, $status, $now,
                            $this->settings->hours($storeId, self::DISCOVERY[$status]), self::BATCH_SIZE);
                    $more[$index] = count($batches[$index]) === self::BATCH_SIZE;
                }
                $key = array_shift($batches[$index]);
                if ($batches[$index] === []) {
                    unset($batches[$index]);
                    if (!$more[$index]) {
                        unset($groups[$index], $more[$index]);
                    }
                }
                if ($key === null) {
                    continue;
                }
                if (hrtime(true) >= $deadline) {
                    return;
                }
                ++$examined;
                $deliveries += (int)$this->deliver(
                    (int)$key['request_id'],
                    (int)$key['version'],
                    $key['kind'] ?? self::DISCOVERY[$status],
                    isset($key['attempts']) ? (int)$key['attempts'] : null
                );
            }
        }
    }

    private function deliver(int $id, int $version, string $kind, ?int $attempts): bool
    {
        $timestamp = $this->clock->gmtTimestamp();
        $now = gmdate(self::UTC_DATETIME, $timestamp);
        $reserved = $attempts === null
            ? $this->queue->reserveNew($id, $version, $kind)
            : $this->queue->reserveRetry($id, $version, $kind, $attempts, $now);
        if (!$reserved) {
            return false;
        }

        $attempts ??= 0;
        try {
            $row = $this->queue->request($id, $kind);
            $timestamp = $this->clock->gmtTimestamp();
            $now = gmdate(self::UTC_DATETIME, $timestamp);
            if ($row === null || (int)$row['version'] !== $version) {
                $this->queue->finish($id, $version, $kind, 'skipped', $attempts);
                return false;
            }
            $recheckAt = gmdate(self::UTC_DATETIME, $timestamp + self::RECHECK_DELAY);
            if (!$this->enabled((int)$row['store_id'])) {
                $this->queue->finish($id, $version, $kind, 'pending', $attempts, $recheckAt);
                return false;
            }
            $dueAt = $this->dueAt($row, $kind, $now);
            if ($dueAt === null) {
                $this->queue->finish($id, $version, $kind, 'skipped', $attempts);
                return false;
            }
            if ($dueAt > $now) {
                $this->queue->finish($id, $version, $kind, 'pending', $attempts, min($dueAt, $recheckAt));
                return false;
            }
            $this->mailer->send($row, $kind);
        } catch (\Throwable $exception) {
            ++$attempts;
            $delay = self::RETRY_DELAYS[$attempts] ?? null;
            $nextAt = $delay === null ? null : gmdate(self::UTC_DATETIME, $this->clock->gmtTimestamp() + $delay);
            $this->queue->finish($id, $version, $kind, $nextAt === null ? 'failed' : 'pending', $attempts, $nextAt);
            $this->logger->warning('Quote reminder delivery failed.', [
                'attempt' => $attempts, 'exception_type' => $exception::class,
            ]);
            return true;
        }

        try {
            $this->queue->finish($id, $version, $kind, 'sent', $attempts + 1);
        } catch (\Throwable $exception) {
            $this->logger->warning('Quote reminder delivery state is uncertain after transport acceptance.', [
                'exception_type' => $exception::class,
            ]);
        }
        return true;
    }

    /** Return the first eligible time for a revision that can still receive this reminder. */
    private function dueAt(array $row, string $kind, string $now): ?string
    {
        $storeId = (int)$row['store_id'];
        $seconds = $this->settings->hours($storeId, $kind) * 3600;
        if ($kind === 'buyer') {
            $buyerAvailable = empty($row['guest_id'])
                ? !empty($row['customer_id'])
                : $this->config->guestEnabled($storeId);
            if ($row['status'] !== 'offered' || $row['expires_at'] === null || $row['expires_at'] <= $now
                || !$row['buyer_enabled'] || !$buyerAvailable
            ) {
                return null;
            }
            return gmdate(self::UTC_DATETIME, strtotime($row['expires_at'] . ' UTC') - $seconds);
        }
        return in_array($row['status'], ['submitted', 'countered'], true)
            ? gmdate(self::UTC_DATETIME, strtotime($row['updated_at'] . ' UTC') + $seconds)
            : null;
    }

    private function enabled(int $storeId): bool
    {
        return $this->config->isEnabled($storeId) && $this->settings->enabled($storeId)
            && !$this->notificationMailer->isDisabled($storeId);
    }
}
