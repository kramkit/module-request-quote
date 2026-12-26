<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Console\Command;

use KramKit\RequestQuote\Model\Payment\Hosted;
use KramKit\RequestQuote\Model\Payment\ReconciliationBusyException;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class HostedPaymentRecheck extends Command
{
    public function __construct(private readonly Hosted $hosted, private readonly State $state)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $singleId = InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY;
        $this->setName('kramkit:request-quote:payment:recheck')
            ->setDescription('Inspect one hosted quote payment and optionally reconcile its recorded Stripe session.')
            ->addOption('order-id', null, $singleId, 'Magento sales order entity ID')
            ->addOption('request-id', null, $singleId, 'Quote request entity ID')
            ->addOption(
                'reconcile',
                null,
                InputOption::VALUE_NONE,
                'Retrieve the recorded session from Stripe and apply verified settlement.'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $orders = $input->getOption('order-id');
        $requests = $input->getOption('request-id');
        $ids = array_merge($orders, $requests);
        if (
            count($ids) !== 1 || !is_string($ids[0]) || !preg_match('/^[0-9]{1,10}$/D', $ids[0])
            || (int)$ids[0] < 1 || (int)$ids[0] > 4294967295
        ) {
            $output->writeln('Supply exactly one positive entity ID using --order-id or --request-id.');
            return Command::INVALID;
        }

        $id = (int)$ids[0];
        try {
            $payment = $this->hosted->operatorState($orders ? $id : null, $requests ? $id : null);
            if ($payment === null) {
                $output->writeln('No linked hosted quote payment was found.');
                return Command::FAILURE;
            }
            $this->displayState($output, $payment);
            if (!$input->getOption('reconcile')) {
                $output->writeln('Local inspection complete. Use --reconcile to recheck the recorded Stripe session.');
                return Command::SUCCESS;
            }
            if (in_array($payment['status'], ['paid', 'expired'], true)) {
                $output->writeln('This hosted payment has already been reconciled.');
                return Command::SUCCESS;
            }
            if ($payment['status'] === 'unknown') {
                $output->writeln('The stored payment state requires operator review.');
                return Command::FAILURE;
            }
            if (!$payment['has_session']) {
                $output->writeln('A recorded Stripe session is required. Check the signed webhook delivery.');
                return Command::FAILURE;
            }

            $orderId = $payment['order_id'];
            $requestId = $payment['request_id'];
            $this->state->emulateAreaCode(
                Area::AREA_CRONTAB,
                fn () => $this->hosted->operatorRecheck($orderId, $requestId)
            );
            $payment = $this->hosted->operatorState($orderId, $requestId);
            if ($payment === null) {
                $output->writeln('The linked payment could not be read after reconciliation.');
                return Command::FAILURE;
            }
            $this->displayState($output, $payment);
            if (in_array($payment['status'], ['review', 'pending', 'unknown'], true)) {
                $output->writeln('The payment still requires follow-up.');
                return Command::FAILURE;
            }
            return Command::SUCCESS;
        } catch (ReconciliationBusyException) {
            $output->writeln('Payment reconciliation is already running. Check the state again after it completes.');
        } catch (LocalizedException | \Stripe\Exception\AuthenticationException
            | \Stripe\Exception\InvalidRequestException
        ) {
            $output->writeln('The payment requires review. Check the order and configured Stripe account.');
        } catch (\Throwable) {
            $output->writeln('The payment check could not complete. Check Magento and Stripe availability before retrying.');
        }
        return Command::FAILURE;
    }

    private function displayState(OutputInterface $output, array $payment): void
    {
        $output->writeln(sprintf(
            'Order entity ID %d | Quote request ID %d | Payment state %s | Stripe session %s',
            $payment['order_id'],
            $payment['request_id'],
            $payment['status'],
            $payment['has_session'] ? 'recorded' : 'missing'
        ));
    }
}
