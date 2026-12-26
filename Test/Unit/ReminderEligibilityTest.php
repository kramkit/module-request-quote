<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Cron\Reminder\Send;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Notification\Mailer as NotificationMailer;
use KramKit\RequestQuote\Model\Reminder\Mailer;
use KramKit\RequestQuote\Model\Reminder\Queue;
use KramKit\RequestQuote\Model\Reminder\Settings;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ReminderEligibilityTest extends TestCase
{
    private const NOW = '2026-12-26 09:00:00';
    private const KEY = ['request_id' => 18, 'version' => 3];
    private const OFFER = self::KEY + ['store_id' => 1, 'status' => 'offered', 'expires_at' => '2026-12-27 09:00:00',
        'customer_id' => 5, 'guest_id' => null, 'buyer_enabled' => true];

    public function testSendAtTheWindowBoundaryUsesTheReservedRevision(): void
    {
        $queue = $this->discovery();
        $queue->expects(self::once())->method('finish')->with(18, 3, 'buyer', 'sent', 1);
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::once())->method('send')->with(self::OFFER, 'buyer');
        $this->job($queue, $mailer)->execute();
    }

    #[DataProvider('invalidOffers')]
    public function testRevisionAndBuyerEligibilityAreRecheckedAfterDiscovery(array $changes): void
    {
        $queue = $this->discovery($changes + self::OFFER);
        $queue->expects(self::once())->method('finish')->with(18, 3, 'buyer', 'skipped', 0);
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::never())->method('send');
        $this->job($queue, $mailer)->execute();
    }

    public static function invalidOffers(): array
    {
        return [
            'customer opt-out' => [['buyer_enabled' => false]],
            'stale revision' => [['version' => 4]],
            'accepted offer' => [['status' => 'accepted']],
            'expired offer' => [['expires_at' => self::NOW]],
            'guest access disabled' => [['customer_id' => null, 'guest_id' => 13]],
        ];
    }

    public function testPendingRetryWaitsUntilItsReconfiguredWindowWithoutSpendingAnAttempt(): void
    {
        $queue = $this->retry(['expires_at' => '2026-12-27 09:00:01'] + self::OFFER);
        $queue->expects(self::once())->method('finish')->with(18, 3, 'buyer', 'pending', 1, '2026-12-26 09:00:01');
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::never())->method('send');
        $this->job($queue, $mailer)->execute();
    }

    public function testStoreDisablementDefersPendingRetryWithoutSpendingAnAttempt(): void
    {
        $queue = $this->retry(self::OFFER);
        $queue->expects(self::exactly(3))->method('due')->with(2);
        $queue->expects(self::once())->method('finish')->with(18, 3, 'buyer', 'pending', 1, '2026-12-26 09:05:00');
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::never())->method('send');
        $this->job($queue, $mailer, [2], [1, 2])->execute();
    }

    public function testQueuesAreNotReadWhenNoStoreHasRemindersEnabled(): void
    {
        $queue = $this->createMock(Queue::class);
        $queue->expects(self::never())->method('due');
        $queue->expects(self::never())->method('retries');
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::never())->method('send');
        $this->job($queue, $mailer, [])->execute();
    }

    public function testTransportSecondFailureBacksOffFifteenMinutes(): void
    {
        $queue = $this->retry(self::OFFER);
        $queue->expects(self::once())->method('finish')->with(18, 3, 'buyer', 'pending', 2, '2026-12-26 09:15:00');
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::once())->method('send')->willThrowException(new \RuntimeException('Synthetic failure'));
        $this->job($queue, $mailer)->execute();
    }

    public function testResultWriteFailureAfterAcceptanceDoesNotScheduleARetry(): void
    {
        $queue = $this->discovery();
        $queue->expects(self::once())->method('finish')->with(18, 3, 'buyer', 'sent', 1)
            ->willThrowException(new \RuntimeException('Synthetic write failure'));
        $mailer = $this->createMock(Mailer::class);
        $mailer->expects(self::once())->method('send');
        $this->job($queue, $mailer)->execute();
    }

    public function testBackloggedStoreViewsShareTheGlobalDeliveryLimit(): void
    {
        $queue = $this->createMock(Queue::class);
        $queue->method('due')->willReturnCallback(static function (int $store, string $status): array {
            if ($status !== 'offered') {
                return [];
            }
            return array_map(static fn(int $i): array => ['request_id' => $store * 100 + $i, 'version' => 3], range(1, 20));
        });
        $queue->expects(self::exactly(20))->method('reserveNew')->willReturn(true);
        $queue->method('request')->willReturnCallback(static fn(int $id): array => [
            'request_id' => $id, 'store_id' => intdiv($id, 100),
        ] + self::OFFER);
        $mailer = $this->createMock(Mailer::class);
        $counts = [];
        $mailer->expects(self::exactly(20))->method('send')->willReturnCallback(static function (array $row) use (&$counts): void {
            $counts[$row['store_id']] = ($counts[$row['store_id']] ?? 0) + 1;
        });
        $this->job($queue, $mailer, [1, 2], [1, 2])->execute();
        ksort($counts);
        self::assertSame([1 => 10, 2 => 10], $counts);
    }

    private function discovery(array $row = self::OFFER): Queue
    {
        $queue = $this->createMock(Queue::class);
        $queue->method('due')->willReturnCallback(static fn(int $store, string $status): array =>
            $status === 'offered' ? [self::KEY] : []);
        $queue->expects(self::once())->method('reserveNew')->with(18, 3, 'buyer')->willReturn(true);
        $queue->expects(self::once())->method('request')->with(18, 'buyer')->willReturn($row);
        return $queue;
    }

    private function retry(array $row): Queue
    {
        $queue = $this->createMock(Queue::class);
        $queue->method('retries')->willReturn([self::KEY + ['kind' => 'buyer', 'attempts' => 1]]);
        $queue->expects(self::once())->method('reserveRetry')->with(18, 3, 'buyer', 1, self::NOW)->willReturn(true);
        $queue->expects(self::once())->method('request')->with(18, 'buyer')->willReturn($row);
        return $queue;
    }

    private function job(Queue $queue, Mailer $mailer, array $enabledStoreIds = [1], array $storeIds = [1]): Send
    {
        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturnCallback(static fn (int $id): bool => in_array($id, $enabledStoreIds, true));
        $settings = $this->createStub(Settings::class);
        $settings->method('enabled')->willReturn(true);
        $settings->method('hours')->willReturn(24);
        $notificationMailer = $this->createStub(NotificationMailer::class);
        $notificationMailer->method('isDisabled')->willReturn(false);
        $stores = $this->createStub(StoreManagerInterface::class);
        $views = [];
        foreach ($storeIds as $id) {
            $store = $this->createStub(Store::class);
            $store->method('getId')->willReturn($id);
            $views[] = $store;
        }
        $stores->method('getStores')->willReturn($views);
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::once())->method('lock')->with('kramkit_requestquote_reminders', 0)->willReturn(true);
        $lock->expects(self::once())->method('unlock')->with('kramkit_requestquote_reminders')->willReturn(true);
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(strtotime(self::NOW . ' UTC'));
        return new Send($queue, $settings, $config, $mailer, $notificationMailer, $stores, $lock, $clock,
            $this->createStub(LoggerInterface::class));
    }
}
