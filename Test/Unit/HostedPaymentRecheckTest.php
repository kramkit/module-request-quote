<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Console\Command\HostedPaymentRecheck;
use KramKit\RequestQuote\Model\Payment\Hosted;
use KramKit\RequestQuote\Model\Payment\ReconciliationBusyException;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class HostedPaymentRecheckTest extends TestCase
{
    private const PAYMENT = ['order_id' => 17, 'request_id' => 42, 'status' => 'review', 'has_session' => true];

    #[DataProvider('invalidSelectors')]
    public function testInvalidSelectorNeverLoadsPayment(array $input): void
    {
        $hosted = $this->createMock(Hosted::class);
        $hosted->expects(self::never())->method('operatorState');
        $hosted->expects(self::never())->method('operatorRecheck');
        self::assertSame(Command::INVALID, $this->tester($hosted)->execute($input));
    }

    public static function invalidSelectors(): array
    {
        return [
            'missing' => [[]],
            'both' => [['--order-id' => ['17'], '--request-id' => ['42']]],
            'repeated' => [['--order-id' => ['17', '18']]],
            'several in one value' => [['--order-id' => ['17,18']]],
            'out of range' => [['--request-id' => ['4294967296']]],
            'zero' => [['--order-id' => ['0']]],
        ];
    }

    public function testLocalInspectionNeverReconciles(): void
    {
        $hosted = $this->createMock(Hosted::class);
        $hosted->expects(self::once())->method('operatorState')->with(null, 42)->willReturn(self::PAYMENT);
        $hosted->expects(self::never())->method('operatorRecheck');

        $tester = $this->tester($hosted);
        self::assertSame(Command::SUCCESS, $tester->execute(['--request-id' => ['42']]));
        self::assertStringContainsString('Order entity ID 17 | Quote request ID 42 | Payment state review', $tester->getDisplay());
    }

    #[DataProvider('noProviderChecks')]
    public function testNoRecheckForMissingSessionOrSettledState(?array $payment, int $exitCode): void
    {
        $hosted = $this->createMock(Hosted::class);
        $hosted->expects(self::once())->method('operatorState')->with(17, null)->willReturn($payment);
        $hosted->expects(self::never())->method('operatorRecheck');
        self::assertSame($exitCode, $this->tester($hosted)->execute(['--order-id' => ['17'], '--reconcile' => true]));
    }

    public static function noProviderChecks(): array
    {
        return [
            'not found' => [null, Command::FAILURE],
            'unknown' => [array_replace(self::PAYMENT, ['status' => 'unknown']), Command::FAILURE],
            'no stored session' => [array_replace(self::PAYMENT, ['has_session' => false]), Command::FAILURE],
            'already paid' => [array_replace(self::PAYMENT, ['status' => 'paid']), Command::SUCCESS],
            'already expired' => [array_replace(self::PAYMENT, ['status' => 'expired']), Command::SUCCESS],
        ];
    }

    public function testExplicitRecheckReadsNewState(): void
    {
        $hosted = $this->createMock(Hosted::class);
        $hosted->expects(self::exactly(2))->method('operatorState')->willReturnMap([
            [null, 42, self::PAYMENT],
            [17, 42, array_replace(self::PAYMENT, ['status' => 'paid'])],
        ]);
        $hosted->expects(self::once())->method('operatorRecheck')->with(17, 42);

        $tester = $this->tester($hosted, true);
        self::assertSame(Command::SUCCESS, $tester->execute(['--request-id' => ['42'], '--reconcile' => true]));
        self::assertStringContainsString('Payment state review', $tester->getDisplay());
        self::assertStringContainsString('Payment state paid', $tester->getDisplay());
    }

    #[DataProvider('failureMessages')]
    public function testFailuresDoNotExposeExceptionDetails(\Throwable $exception, string $message): void
    {
        $hosted = $this->createMock(Hosted::class);
        $hosted->expects(self::once())->method('operatorState')->willReturn(self::PAYMENT);
        $hosted->expects(self::once())->method('operatorRecheck')->willThrowException($exception);

        $tester = $this->tester($hosted, true);
        self::assertSame(Command::FAILURE, $tester->execute(['--order-id' => ['17'], '--reconcile' => true]));
        self::assertStringContainsString($message, $tester->getDisplay());
        self::assertStringNotContainsString('private details', $tester->getDisplay());
    }

    public static function failureMessages(): array
    {
        return [
            'busy' => [new ReconciliationBusyException('private details'), 'already running'],
            'failed' => [new \RuntimeException('private details'), 'could not complete'],
        ];
    }

    private function tester(Hosted $hosted, bool $reconcile = false): CommandTester
    {
        $state = $this->createMock(State::class);
        $state->expects($reconcile ? self::once() : self::never())->method('emulateAreaCode')
            ->with(Area::AREA_CRONTAB)->willReturnCallback(static fn ($area, callable $operation) => $operation());
        return new CommandTester(new HostedPaymentRecheck($hosted, $state));
    }
}
