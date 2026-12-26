<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Checkout;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Container\OrderIdentity;
use Magento\Store\Model\ScopeInterface;

/** Authorize a single native conversion of the exact cart checked by the buyer. */
class OrderGuard
{
    private ?Quote $current = null;
    private array $review = [];

    public function __construct(
        private readonly Totals $totals,
        private readonly Offer $offer,
        private readonly ScopeConfigInterface $config
    ) {
    }

    public function during(Quote $quote, array $review, callable $place): Order
    {
        if ($this->current !== null) {
            throw new LocalizedException(__('An order is already being placed.'));
        }
        $this->current = $quote;
        $this->review = $review;
        try {
            return $place();
        } finally {
            $this->current = null;
            $this->review = [];
        }
    }

    public function beforePlacement(Quote $quote, Order $order): void
    {
        if (!$quote->getData('kramkit_rfq_id') && $this->current !== $quote) {
            return;
        }
        if ($this->current !== $quote || $quote->getIsActive()
            || (int)$quote->getData('kramkit_rfq_id') !== (int)$this->review['request']['request_id']
        ) {
            throw new LocalizedException(__('Use the original quote request to place this order.'));
        }
        $request = $this->review['request'];
        $this->offer->assertValidUntil($request['expires_at']);
        if ($this->totals->quote($quote, $request) !== $this->review['totals']) {
            throw new LocalizedException(__('The order total changed. Please review it again.'));
        }
        $this->totals->order($order, $quote, $this->review);
        $order->setData('kramkit_rfq_id', (int)$request['request_id']);
        $order->setData('kramkit_rfq_version', (int)$request['version'] + (int)($request['status'] === 'offered'));
        // Queue async receipts in the same transaction. Defer synchronous transport until after commit.
        $send = $order->getCanSendNewEmailFlag() && $this->config->isSetFlag(
            OrderIdentity::XML_PATH_EMAIL_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $order->getStoreId()
        );
        $async = $this->config->isSetFlag('sales_email/general/async_sending');
        $order->setSendEmail($send);
        $order->setData('kramkit_rfq_send_email', $send && !$async);
        $order->setCanSendNewEmailFlag(false);
    }
}
