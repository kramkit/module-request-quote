<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Cron;

use KramKit\RequestQuote\Model\Payment\Hosted;
use KramKit\RequestQuote\Model\Payment\ReconciliationBusyException;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

class ReconcilePayments
{
    private const LOCK = 'kramkit_rfq_payments';

    public function __construct(
        private readonly Hosted $hosted,
        private readonly LockManagerInterface $lock,
        private readonly LoggerInterface $logger,
        private readonly int $timeBudgetSeconds = 45
    ) {
    }

    public function execute(): void
    {
        if (!$this->lock->lock(self::LOCK, 0)) {
            return;
        }
        try {
            $deadline = hrtime(true) + $this->timeBudgetSeconds * 1_000_000_000;
            foreach ($this->hosted->due() as $id) {
                // Leave untouched orders due for the next run. Never interrupt settlement in progress.
                if (hrtime(true) >= $deadline) {
                    break;
                }
                try {
                    $this->hosted->refresh((int)$id);
                } catch (ReconciliationBusyException) {
                    continue;
                } catch (\Throwable $exception) {
                    $this->hosted->postpone((int)$id);
                    $this->logger->error('Quote payment reconciliation requires review.', [
                        'order_id' => (int)$id, 'exception_type' => $exception::class,
                    ]);
                }
            }
        } finally {
            $this->lock->unlock(self::LOCK);
        }
    }
}
