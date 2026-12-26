<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Payment;

use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;

class OrderProtection
{
    public function __construct(
        private readonly Requests $requests,
        private readonly SettlementScope $scope
    ) {
    }

    public function blocks(Order $order, string $action): bool
    {
        $id = (int)$order->getId();
        return $id > 0 && $order->getData('kramkit_rfq_id')
            && !$this->scope->allows($id, $action) && $this->requiresSettlement($id);
    }

    public function blocksShippingCapability(Order $order): bool
    {
        // Magento's order resource needs the native answer when choosing Processing or Complete after capture.
        return !$this->isInvoiceSettlement($order) && $this->blocks($order, 'ship');
    }

    public function assertCanSave(Order $order): void
    {
        $id = (int)$order->getId();
        if ($id < 1 || ((int)$order->getOrigData('entity_id') === $id && !$order->getOrigData('kramkit_rfq_id'))) {
            return;
        }
        if ($this->isInvoiceSettlement($order)
            || ($order->getState() === Order::STATE_CANCELED && $this->scope->allows($id, 'cancel'))
        ) {
            return;
        }
        // An API update may supply a new order object without any original values or RFQ fields.
        if ($this->requiresSettlement($id)) {
            throw new LocalizedException(__('This quote order is awaiting payment reconciliation.'));
        }
    }

    public function assertDocumentWrite(string $action, int $orderId, int $documentId, int $originalOrderId): void
    {
        $this->assertDocumentOrder($orderId, $action);
        if ($documentId > 0 && $originalOrderId < 1) {
            // Magento permits an existing document update with an ID and no submitted order reference.
            [$table, $column] = match ($action) {
                'invoice' => ['sales_invoice', 'order_id'],
                'ship' => ['sales_shipment', 'order_id'],
                'address' => ['sales_order_address', 'parent_id'],
            };
            $db = $this->requests->connection();
            $originalOrderId = (int)$db->fetchOne($db->select()->from($this->requests->table($table), $column)
                ->where('entity_id = ?', $documentId));
        }
        if ($originalOrderId !== $orderId) {
            $this->assertDocumentOrder($originalOrderId, $action);
        }
    }

    private function assertDocumentOrder(int $orderId, string $action): void
    {
        if ($orderId > 0 && !$this->scope->allows($orderId, $action) && $this->requiresSettlement($orderId)) {
            throw new LocalizedException(__('This quote order is awaiting payment reconciliation.'));
        }
    }

    private function requiresSettlement(int $orderId): bool
    {
        $db = $this->requests->connection();
        $status = $db->fetchOne($db->select()->from($this->requests->table('kramkit_rfq_payment'), 'status')
            ->where('order_id = ?', $orderId));
        return $status !== false && !in_array($status, ['paid', 'expired'], true);
    }

    private function isInvoiceSettlement(Order $order): bool
    {
        return $this->scope->allows((int)$order->getId(), 'invoice')
            && in_array($order->getState(), [Order::STATE_PROCESSING, Order::STATE_COMPLETE], true)
            && bccomp((string)$order->getTotalPaid(), (string)$order->getGrandTotal(), 4) === 0;
    }
}
