<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Cron\ReconcilePayments;
use KramKit\RequestQuote\Model\Payment\Hosted;
use KramKit\RequestQuote\Model\Payment\ReconciliationBusyException;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class HostedPaymentCronTest extends TestCase
{
    public function testExpiredBudgetLeavesOrdersDueAndReleasesTheLock(): void
    {
        $hosted = $this->createMock(Hosted::class);
        $hosted->expects(self::once())->method('due')->willReturn([17, 18]);
        $hosted->expects(self::never())->method('refresh');
        $hosted->expects(self::never())->method('postpone');
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::once())->method('lock')->willReturn(true);
        $lock->expects(self::once())->method('unlock')->willReturn(true);
        (new ReconcilePayments($hosted, $lock, $this->createStub(LoggerInterface::class), 0))->execute();
    }

    public function testBusyPaymentKeepsScheduleWhileCronContinues(): void
    {
        $attempts = [];
        $hosted = $this->createMock(Hosted::class);
        $hosted->expects(self::once())->method('due')->willReturn(['17', '18']);
        $hosted->expects(self::exactly(2))->method('refresh')->willReturnCallback(
            static function (int $id) use (&$attempts): ?string {
                $attempts[] = $id;
                if ($id === 17) {
                    throw new ReconciliationBusyException('Payment reconciliation is already running.');
                }
                return null;
            }
        );
        $hosted->expects(self::never())->method('postpone');

        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::once())->method('lock')->with('kramkit_rfq_payments', 0)->willReturn(true);
        $lock->expects(self::once())->method('unlock')->with('kramkit_rfq_payments')->willReturn(true);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        (new ReconcilePayments($hosted, $lock, $logger))->execute();
        self::assertSame([17, 18], $attempts);
    }
}
