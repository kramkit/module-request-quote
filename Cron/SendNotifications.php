<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Cron;

use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Notification\Mailer;
use KramKit\RequestQuote\Model\Notification\Queue;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Psr\Log\LoggerInterface;

class SendNotifications
{
    private const LOCK_NAME = 'kramkit_requestquote_notification_delivery';
    private const BATCH_SIZE = 20;
    private const BUDGET_NANOSECONDS = 45_000_000_000;
    private const RETRY_SECONDS = [1 => 300, 2 => 900];
    private const UTC_DATETIME = 'Y-m-d H:i:s';

    /**
     * Set up bounded delivery for the default cron group.
     */
    public function __construct(
        private readonly Queue $queue,
        private readonly Mailer $mailer,
        private readonly Config $config,
        private readonly LockManagerInterface $lock,
        private readonly DateTime $clock,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Deliver due notifications while this process holds the delivery lock.
     */
    public function execute(): void
    {
        if (!$this->lock->lock(self::LOCK_NAME, 0)) {
            return;
        }

        try {
            $deadline = hrtime(true) + self::BUDGET_NANOSECONDS;
            $now = gmdate(self::UTC_DATETIME, $this->clock->gmtTimestamp());
            foreach ($this->queue->dueKeys($now, self::BATCH_SIZE) as $key) {
                if (hrtime(true) >= $deadline) {
                    break;
                }

                $now = gmdate(self::UTC_DATETIME, $this->clock->gmtTimestamp());
                $event = $this->queue->loadDue((int)$key['request_id'], (int)$key['version'], $now);
                if ($event !== null) {
                    $this->deliver($event, $now);
                }
            }
        } finally {
            if (!$this->lock->unlock(self::LOCK_NAME)) {
                $this->logger->warning('The quote request notification delivery lock could not be released.');
            }
        }
    }

    /**
     * Check the latest revision and record the result of this delivery attempt.
     *
     * @param array $event
     * @param string $now Current UTC datetime
     */
    private function deliver(array $event, string $now): void
    {
        $storeId = (int)$event['store_id'];
        $attempts = (int)$event['notify_attempts'];
        if ((int)$event['version'] !== (int)$event['current_version']
            || ($event['action'] === 'offer' && ($event['expires_at'] === null || $event['expires_at'] <= $now))
            || !$this->config->isEnabled($storeId)
            || (!empty($event['guest_id']) && !$this->config->guestEnabled($storeId))
            || !$this->config->notificationsEnabled($storeId)
            || $this->mailer->isDisabled($storeId)
        ) {
            $this->queue->record($event, Queue::SKIPPED, $attempts);
            return;
        }

        $attempts++;
        try {
            $this->mailer->send($event);
        } catch (\Throwable $exception) {
            $delay = self::RETRY_SECONDS[$attempts] ?? null;
            $nextAt = $delay === null
                ? null
                : gmdate(self::UTC_DATETIME, $this->clock->gmtTimestamp() + $delay);
            $this->logger->warning('Quote request notification delivery failed.', [
                'attempt' => $attempts,
                'exception_type' => $exception::class,
            ]);
            $this->queue->record($event, $nextAt === null ? Queue::FAILED : Queue::PENDING, $attempts, $nextAt);
            return;
        }

        $this->queue->record($event, Queue::SENT, $attempts);
    }
}
