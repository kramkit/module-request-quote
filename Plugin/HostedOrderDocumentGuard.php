<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Plugin;

use KramKit\RequestQuote\Model\Payment\OrderProtection;
use Magento\Framework\Model\AbstractModel;
use Magento\Sales\Api\Data\InvoiceInterface;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\Data\ShipmentInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\AddressRepository;
use Magento\Sales\Model\Order\InvoiceRepository;
use Magento\Sales\Model\Order\ShipmentRepository;
use Magento\Sales\Model\Order\Validation\CanInvoice;
use Magento\Sales\Model\Order\Validation\CanShip;

class HostedOrderDocumentGuard
{
    public function __construct(private readonly OrderProtection $protection)
    {
    }

    public function afterValidate(CanInvoice|CanShip $subject, array $messages, mixed $order): array
    {
        // The Sales API validators implement their own checks and do not call the Order capability methods.
        if ($order instanceof Order && $this->protection->blocks($order, $subject instanceof CanInvoice ? 'invoice' : 'ship')) {
            $messages[] = __('This quote order is awaiting payment reconciliation.');
        }
        return $messages;
    }

    public function beforeSave(
        InvoiceRepository|ShipmentRepository|AddressRepository $subject,
        InvoiceInterface|ShipmentInterface|OrderAddressInterface $entity
    ): void {
        if ($entity instanceof OrderAddressInterface) {
            $action = 'address';
            $orderId = (int)$entity->getParentId();
            $parentField = 'parent_id';
        } else {
            $action = $entity instanceof InvoiceInterface ? 'invoice' : 'ship';
            $orderId = (int)$entity->getOrderId();
            $parentField = 'order_id';
        }
        $originalOrderId = $entity instanceof AbstractModel ? (int)$entity->getOrigData($parentField) : 0;
        $this->protection->assertDocumentWrite($action, $orderId, (int)$entity->getEntityId(), $originalOrderId);
    }
}
