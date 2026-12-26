<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Checkout\OrderGuard;
use KramKit\RequestQuote\Model\Checkout\Placement;
use KramKit\RequestQuote\Model\Checkout\Totals;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection;
use Magento\Framework\Data\Collection\EntityFactoryInterface;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class CheckoutAddressIndexTest extends TestCase
{
    public function testPersistedAddressesAreIndexedByIdBeforeCheckoutEvent(): void
    {
        $addresses = new Collection($this->createStub(EntityFactoryInterface::class));
        $billing = new DataObject(['address_type' => 'billing']);
        $shipping = new DataObject(['address_type' => 'shipping']);
        $addresses->addItem($billing)->addItem($shipping);

        $quote = $this->createMock(Quote::class);
        $quote->expects(self::once())->method('getAddressesCollection')->willReturn($addresses);
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('getTransactionLevel')->willReturn(1);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $quoteResource = $this->createMock(QuoteResource::class);
        $quoteResource->method('getConnection')->willReturn($connection);
        $quoteResource->expects(self::once())->method('save')->with($quote)
            ->willReturnCallback(static function () use ($quote, $billing, $shipping): Quote {
                // Magento assigns IDs after the collection has assigned numeric offsets.
                $quote->setId(10);
                $billing->setId(1);
                $shipping->setId(2);
                return $quote;
            });

        $observed = null;
        $events = $this->createMock(ManagerInterface::class);
        $events->expects(self::once())->method('dispatch')
            ->willReturnCallback(static function ($name, $data) use (&$observed, $addresses): void {
                $observed = [$name, $data, $addresses->getItems()];
                throw new \RuntimeException('Stop after observing checkout.');
            });
        $placement = new Placement(
            $resource,
            $quoteResource,
            $this->createStub(QuoteManagement::class),
            $this->createStub(OrderGuard::class),
            $this->createStub(Totals::class),
            $events,
            $this->createStub(OrderSender::class),
            $this->createStub(LoggerInterface::class)
        );

        try {
            $placement->submit($quote, ['request' => ['request_id' => 42]]);
            self::fail('The checkout event should stop the submission.');
        } catch (LocalizedException $exception) {
            self::assertInstanceOf(\RuntimeException::class, $exception->getPrevious());
        }

        self::assertNotNull($observed);
        self::assertSame('checkout_submit_before', $observed[0]);
        self::assertSame($quote, $observed[1]['quote']);
        self::assertSame([1 => $billing, 2 => $shipping], $observed[2]);
        self::assertSame($billing, $addresses->getItemById(1));
        self::assertSame($shipping, $addresses->getItemById(2));
    }
}
