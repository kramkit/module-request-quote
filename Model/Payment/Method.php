<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Payment;

use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Model\Method\AbstractMethod;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;

/** This method has no card inputs. The hosted session starts only after the order commits. */
class Method extends AbstractMethod
{
    public const CODE = 'kramkit_rfq_stripe';
    protected $_code = self::CODE;
    protected $_isGateway = true;
    protected $_canUseInternal = false;
    protected $_isInitializeNeeded = true;
    protected $_canUseForMultishipping = false;

    public function isAvailable(?CartInterface $quote = null)
    {
        return $quote instanceof Quote && !$quote->getIsActive() && $quote->getData('kramkit_rfq_id')
            && $quote->getData('kramkit_rfq_allow_card')
            && Protocol::eligible((string)$quote->getQuoteCurrencyCode(), (string)$quote->getGrandTotal())
            && $this->canInvoiceQuantities($quote)
            && parent::isAvailable($quote);
    }

    /** Magento 2.4.9 casts shipment quantities to integers when checking completion after invoicing. */
    private function canInvoiceQuantities(Quote $quote): bool
    {
        foreach ($quote->getAllVisibleItems() as $item) {
            $qty = (string)$item->getQty();
            if (!$item->getProduct()->getIsVirtual() && bccomp($qty, bcadd($qty, '0', 0), 4) !== 0) {
                return false;
            }
        }
        return true;
    }

    public function initialize($paymentAction, $stateObject)
    {
        $order = $this->getInfoInstance()->getOrder();
        if (!$order instanceof Order || !$order->getData('kramkit_rfq_id')) {
            throw new LocalizedException(__('This payment method requires a confirmed quote order.'));
        }
        $stateObject->setState(Order::STATE_PENDING_PAYMENT)
            ->setStatus($order->getConfig()->getStateDefaultStatus(Order::STATE_PENDING_PAYMENT))
            ->setIsNotified(false);
        return $this;
    }
}
