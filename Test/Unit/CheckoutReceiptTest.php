<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Checkout\OrderGuard;
use KramKit\RequestQuote\Model\Checkout\Placement;
use KramKit\RequestQuote\Model\Checkout\Totals;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class CheckoutReceiptTest extends TestCase
{
    #[DataProvider('receiptStates')]
    public function testFollowUpRunsWithTheNativeReceiptFlagSuppressed(
        bool $deferredReceipt,
        bool $alreadySent,
        bool $transportFails
    ): void {
        $quote = $this->createStub(Quote::class);
        $order = (new \ReflectionClass(Order::class))->newInstanceWithoutConstructor();
        $order->setId(45);
        $order->setCanSendNewEmailFlag(false);
        $order->setEmailSent($alreadySent);
        $order->setData('kramkit_rfq_send_email', $deferredReceipt);

        $sender = $this->createMock(OrderSender::class);
        $sender->expects($deferredReceipt && !$alreadySent ? self::once() : self::never())->method('send')
            ->with($order)->willReturnCallback(static function (Order $order) use ($transportFails): bool {
                self::assertTrue($order->getCanSendNewEmailFlag());
                if ($transportFails) {
                    throw new \RuntimeException('Transport unavailable.');
                }
                return true;
            });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($transportFails ? self::once() : self::never())->method('error')
            ->with('Quote order receipt failed.', ['order_id' => 45, 'type' => \RuntimeException::class]);
        $events = $this->createMock(ManagerInterface::class);
        $events->expects(self::once())->method('dispatch')
            ->with('checkout_submit_all_after', ['quote' => $quote, 'order' => $order])
            ->willReturnCallback(static function () use ($order): void {
                self::assertFalse($order->getCanSendNewEmailFlag());
            });
        $placement = new Placement(
            $this->createStub(ResourceConnection::class),
            $this->createStub(QuoteResource::class),
            $this->createStub(QuoteManagement::class),
            $this->createStub(OrderGuard::class),
            $this->createStub(Totals::class),
            $events,
            $sender,
            $logger
        );

        $placement->afterCommit($quote, $order);
    }

    public static function receiptStates(): array
    {
        return [
            'synchronous receipt' => [true, false, false],
            'transport exception' => [true, false, true],
            'already sent' => [true, true, false],
            'asynchronous or disabled receipt' => [false, false, false],
        ];
    }
}
