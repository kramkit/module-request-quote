<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Checkout;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Psr\Log\LoggerInterface;

class Placement
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly QuoteResource $quoteResource,
        private readonly QuoteManagement $management,
        private readonly OrderGuard $guard,
        private readonly Totals $totals,
        private readonly ManagerInterface $events,
        private readonly OrderSender $sender,
        private readonly LoggerInterface $logger
    ) {
    }

    /** All writes must participate in the transaction holding the RFQ row lock. */
    public function submit(Quote $quote, array $review): Order
    {
        $db = $this->resource->getConnection();
        if ($db->getTransactionLevel() !== 1 || $db !== $this->resource->getConnection('sales')
            || $db !== $this->quoteResource->getConnection() || $quote->getIsActive() || $quote->getId()
        ) {
            throw new LocalizedException(__('This store cannot place a separate offer order. Please contact the seller.'));
        }
        try {
            $this->quoteResource->save($quote);
            // New addresses were appended under numeric offsets. Native billing persistence looks them up
            // by database ID, so a billing ID of 1 can otherwise overwrite the shipping address at offset 1.
            $addresses = $quote->getAddressesCollection();
            $saved = $addresses->getItems();
            $addresses->removeAllItems();
            foreach ($saved as $address) {
                $addresses->addItem($address);
            }
            $this->events->dispatch('checkout_submit_before', ['quote' => $quote]);
            $order = $this->guard->during($quote, $review, function () use ($quote): Order {
                $order = $this->management->submit($quote);
                if (!$order instanceof Order || !$order->getId() || !$order->getIncrementId() || $order->isCanceled()) {
                    throw new LocalizedException(__('Magento could not confirm the order.'));
                }
                return $order;
            });
            if ((int)$order->getData('kramkit_rfq_id') !== (int)$review['request']['request_id']
                || $this->totals->quote($quote, $review['request']) !== $review['totals']
            ) {
                throw new LocalizedException(__('Order verification failed.'));
            }
            $this->totals->order($order, $quote, $review);
            return $order;
        } catch (\Throwable $e) {
            $this->logger->error('Quote request order placement failed.', [
                'request_id' => (int)$review['request']['request_id'], 'exception_type' => $e::class,
            ]);
            throw new LocalizedException(
                __('The order could not be placed. Check availability and payment, then review your offer again.'),
                $e instanceof \Exception ? $e : null
            );
        }
    }

    /** A transport or extension failure after commit cannot invalidate an existing order. */
    public function afterCommit(Quote $quote, Order $order): void
    {
        if ($order->getData('kramkit_rfq_send_email') && !$order->getEmailSent()) {
            try {
                $order->setCanSendNewEmailFlag(true);
                $this->sender->send($order);
            } catch (\Throwable $e) {
                $this->logger->error('Quote order receipt failed.', ['order_id' => $order->getId(), 'type' => $e::class]);
            } finally {
                $order->setCanSendNewEmailFlag(false);
            }
        }
        try {
            $this->events->dispatch('checkout_submit_all_after', ['quote' => $quote, 'order' => $order]);
        } catch (\Throwable $e) {
            $this->logger->error('Quote order follow-up failed.', ['order_id' => $order->getId(), 'type' => $e::class]);
        }
    }
}
