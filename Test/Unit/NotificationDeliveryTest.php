<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Cron\SendNotifications;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Notification\Mailer;
use KramKit\RequestQuote\Model\Notification\Queue;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class NotificationDeliveryTest extends TestCase
{
    private const NOW = '2026-12-26 09:00:00';
    private const LOCK = 'kramkit_requestquote_notification_delivery';
    private const EVENT = [
        'request_id' => '17',
        'version' => '2',
        'current_version' => '2',
        'store_id' => '4',
        'action' => 'offer',
        'actor_type' => 'seller',
        'expires_at' => '2026-12-26 09:00:01',
        'notify_attempts' => '0',
        'customer_email' => 'buyer@example.test',
    ];

    private Queue&MockObject $queue;
    private Mailer&MockObject $mailer;
    private Config&MockObject $config;
    private LockManagerInterface&MockObject $lock;
    private LoggerInterface&MockObject $logger;
    private SendNotifications $job;

    protected function setUp(): void
    {
        $this->queue = $this->createMock(Queue::class);
        $this->mailer = $this->createMock(Mailer::class);
        $this->config = $this->createMock(Config::class);
        $this->lock = $this->createMock(LockManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(strtotime(self::NOW . ' UTC'));
        $this->job = new SendNotifications(
            $this->queue,
            $this->mailer,
            $this->config,
            $this->lock,
            $clock,
            $this->logger
        );
    }

    public function testRecordsDeliveryAndReleasesLock(): void
    {
        $this->expectEvent(self::EVENT);
        $this->enableDelivery(4);
        $this->mailer->expects(self::once())->method('send')->with(self::EVENT);
        $this->queue->expects(self::once())->method('record')->with(self::EVENT, Queue::SENT, 1);
        $this->logger->expects(self::never())->method('warning');

        $this->job->execute();
    }

    public function testLeavesWorkAloneWhileAnotherWorkerHoldsLock(): void
    {
        $this->lock->expects(self::once())->method('lock')->with(self::LOCK, 0)->willReturn(false);
        $this->lock->expects(self::never())->method('unlock');
        $this->queue->expects(self::never())->method('dueKeys');
        $this->mailer->expects(self::never())->method('send');
        $this->config->expects(self::never())->method('isEnabled');
        $this->logger->expects(self::never())->method('warning');

        $this->job->execute();
    }

    public function testReleasesLockIfQueueReadFails(): void
    {
        $this->expectLock();
        $this->queue->expects(self::once())->method('dueKeys')
            ->willThrowException(new \RuntimeException('Queue error'));
        $this->mailer->expects(self::never())->method('send');
        $this->config->expects(self::never())->method('isEnabled');
        $this->logger->expects(self::never())->method('warning');
        $this->expectExceptionMessage('Queue error');

        $this->job->execute();
    }

    public function testDoesNotProcessRemovedEvent(): void
    {
        $this->expectEvent(null);
        $this->mailer->expects(self::never())->method('send');
        $this->queue->expects(self::never())->method('record');
        $this->config->expects(self::never())->method('isEnabled');
        $this->logger->expects(self::never())->method('warning');

        $this->job->execute();
    }

    #[DataProvider('skippedEvents')]
    public function testSkipsIneligibleEvents(
        array $changes,
        bool $moduleEnabled,
        bool $notificationsEnabled,
        bool $mailDisabled
    ): void {
        $event = array_replace(self::EVENT, $changes);
        $this->expectEvent($event);
        $this->config->expects(self::atMost(1))->method('isEnabled')->with(4)->willReturn($moduleEnabled);
        $this->config->expects(self::atMost(1))->method('notificationsEnabled')->with(4)
            ->willReturn($notificationsEnabled);
        $this->mailer->method('isDisabled')->with(4)->willReturn($mailDisabled);
        $this->mailer->expects(self::never())->method('send');
        $this->queue->expects(self::once())->method('record')->with($event, Queue::SKIPPED, 0);
        $this->logger->expects(self::never())->method('warning');

        $this->job->execute();
    }

    public static function skippedEvents(): iterable
    {
        yield 'superseded' => [['current_version' => '3'], true, true, false];
        yield 'offer expires now' => [['expires_at' => self::NOW], true, true, false];
        yield 'offer has no expiry' => [['expires_at' => null], true, true, false];
        yield 'module disabled' => [[], false, true, false];
        yield 'notifications disabled' => [[], true, false, false];
        yield 'Magento email disabled' => [[], true, true, true];
    }

    #[DataProvider('retryOutcomes')]
    public function testRetriesAndThenMarksFailed(int $attempts, string $status, ?string $nextAt): void
    {
        $event = array_replace(self::EVENT, [
            'notify_attempts' => (string)$attempts,
            'actor_type' => 'buyer',
            'action' => 'submit',
            'expires_at' => null,
        ]);
        $this->expectEvent($event);
        $this->enableDelivery(4);
        $this->mailer->expects(self::once())->method('send')->with($event)
            ->willThrowException(new \RuntimeException('Rejected sensitive-recipient@example.test'));
        $this->logger->expects(self::once())->method('warning')->with(
            'Quote request notification delivery failed.',
            ['attempt' => $attempts + 1, 'exception_type' => \RuntimeException::class]
        );
        $this->queue->expects(self::once())->method('record')->with($event, $status, $attempts + 1, $nextAt);

        $this->job->execute();
    }

    public static function retryOutcomes(): iterable
    {
        yield [0, Queue::PENDING, '2026-12-26 09:05:00'];
        yield [1, Queue::PENDING, '2026-12-26 09:15:00'];
        yield [2, Queue::FAILED, null];
    }

    private function expectEvent(?array $event): void
    {
        $this->expectLock();
        $this->queue->expects(self::once())->method('dueKeys')->with(self::NOW, 20)
            ->willReturn([['request_id' => '17', 'version' => '2']]);
        $this->queue->expects(self::once())->method('loadDue')->with(17, 2, self::NOW)->willReturn($event);
    }

    private function expectLock(): void
    {
        $this->lock->expects(self::once())->method('lock')->with(self::LOCK, 0)->willReturn(true);
        $this->lock->expects(self::once())->method('unlock')->with(self::LOCK)->willReturn(true);
    }

    private function enableDelivery(int $storeId): void
    {
        $this->config->expects(self::once())->method('isEnabled')->with($storeId)->willReturn(true);
        $this->config->expects(self::once())->method('notificationsEnabled')->with($storeId)->willReturn(true);
        $this->mailer->expects(self::once())->method('isDisabled')->with($storeId)->willReturn(false);
    }
}
