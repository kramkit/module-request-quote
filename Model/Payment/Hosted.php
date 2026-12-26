<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Payment;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;

class Hosted
{
    private const TABLE = 'kramkit_rfq_payment';
    private const ACTIVE = ['pending', 'checking', 'open', 'review'];
    private const SETTLED = ['paid', 'expired'];

    public function __construct(
        private readonly Requests $requests,
        private readonly Access $access,
        private readonly Settings $settings,
        private readonly Gateway $gateway,
        private readonly OrderFactory $factory,
        private readonly OrderResource $resource,
        private readonly OrderRepositoryInterface $orders,
        private readonly SettlementScope $settlementScope,
        private readonly LockManagerInterface $lock
    ) {
    }

    /** A pending payment is committed with its order. No remote operation runs under inventory locks. */
    public function register(Order $order): void
    {
        if ($order->getPayment()->getMethod() !== Method::CODE) {
            return;
        }
        $store = (int)$order->getStoreId();
        if (!$this->settings->enabled($store) || $order->getState() !== Order::STATE_PENDING_PAYMENT) {
            throw new LocalizedException(__('Card payment is unavailable. Review your payment method.'));
        }
        $now = gmdate('Y-m-d H:i:s');
        $this->requests->connection()->insert($this->requests->table(self::TABLE), [
            'order_id' => $order->getId(),
            'store_id' => $store,
            'reference' => bin2hex(random_bytes(32)),
            'live' => (int)$this->settings->live($store),
            'key_hash' => hash('sha256', $this->settings->key($store)),
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
            'next_at' => gmdate('Y-m-d H:i:s', time() + 120),
        ]);
    }

    public function buyerState(int $requestId): ?string
    {
        $request = $this->requests->get($this->requests->select($this->access->buyer()), $requestId);
        return $this->record((int)$request['order_id'])['status'] ?? null;
    }

    public function redirectForBuyer(int $requestId): ?string
    {
        $request = $this->requests->get($this->requests->select($this->access->buyer()), $requestId);
        $id = (int)$request['order_id'];
        if (!$id || !$this->record($id)) {
            return null;
        }
        return $this->refresh($id, (int)$request['customer_id']);
    }

    /** A webhook only requests reconciliation. Never trust a browser or webhook total as proof of payment. */
    public function notify(array $session, int $store): void
    {
        $reference = $session['client_reference_id'] ?? null;
        if (!is_string($reference) || !preg_match('/^[a-f0-9]{64}$/D', $reference)) {
            return;
        }
        $db = $this->requests->connection();
        $row = $db->fetchRow($db->select()->from($this->requests->table(self::TABLE))
            ->where('reference = ?', $reference)->where('store_id = ?', $store));
        if (!$row || (bool)$row['live'] !== ($session['livemode'] ?? null)) {
            return;
        }
        $id = $session['id'] ?? '';
        if (is_string($id) && preg_match('/^cs_(test|live)_[a-zA-Z0-9]+$/D', $id)
            && ($row['session_id'] === null || $row['session_id'] === $id)
        ) {
            // A signed event may arrive after Stripe accepted creation but before Magento stored the ID.
            $this->update((int)$row['order_id'], null, $id);
        }
    }

    public function due(): array
    {
        $db = $this->requests->connection();
        return $db->fetchCol($db->select()->from($this->requests->table(self::TABLE), 'order_id')
            ->where('next_at <= ?', gmdate('Y-m-d H:i:s'))->where('status IN (?)', self::ACTIVE)
            ->where("status <> 'review' OR session_id IS NOT NULL")->order('next_at ASC')->limit(20));
    }

    public function refresh(int $id, ?int $buyer = null): ?string
    {
        return $this->update($id, $buyer, null);
    }

    /** @return array{order_id:int,request_id:int,status:string,has_session:bool}|null */
    public function operatorState(?int $orderId, ?int $requestId): ?array
    {
        if ($orderId === null && $requestId === null) {
            throw new \InvalidArgumentException('A payment identifier is required.');
        }
        $db = $this->requests->connection();
        // Customer deletion removes the negotiation and clears the sales order's customer ID.
        // The unique request ID and accepted revision on the retained order still identify its payment.
        $select = $db->select()->from(['p' => $this->requests->table(self::TABLE)], ['order_id', 'status', 'session_id'])
            ->joinInner(
                ['o' => $this->requests->table('sales_order')],
                'o.entity_id = p.order_id AND o.store_id = p.store_id',
                ['request_id' => 'kramkit_rfq_id']
            )->joinLeft(
                ['r' => $this->requests->table('kramkit_rfq')],
                'r.request_id = o.kramkit_rfq_id',
                []
            )->where('o.kramkit_rfq_id > 0 AND o.kramkit_rfq_version > 0')
            ->where(
                '(r.order_id = p.order_id AND r.store_id = p.store_id AND r.order_version = o.kramkit_rfq_version)'
                . ' OR (r.request_id IS NULL AND o.customer_id IS NULL)'
            );
        if ($orderId !== null) {
            $select->where('p.order_id = ?', $orderId);
        }
        if ($requestId !== null) {
            $select->where('o.kramkit_rfq_id = ?', $requestId);
        }
        $row = $db->fetchRow($select);
        if (!$row) {
            return null;
        }
        $knownStatus = in_array($row['status'], [...self::ACTIVE, ...self::SETTLED], true);
        return [
            'order_id' => (int)$row['order_id'], 'request_id' => (int)$row['request_id'],
            'status' => $knownStatus ? $row['status'] : 'unknown',
            'has_session' => $row['session_id'] !== null,
        ];
    }

    public function operatorRecheck(int $orderId, int $requestId): void
    {
        $this->update($orderId, null, null, $requestId);
    }

    private function update(int $id, ?int $buyer, ?string $sessionId, ?int $operatorRequestId = null): ?string
    {
        $lockName = 'kramkit_rfq_payment_' . $id;
        // Share the lock across all entry points before reading or calling Stripe. Webhooks retry on a busy lock.
        if (!$this->lock->lock($lockName, 0)) {
            throw new ReconciliationBusyException('Payment reconciliation is already running.');
        }
        try {
            return $this->reconcile($id, $buyer, $sessionId, $operatorRequestId);
        } finally {
            $this->lock->unlock($lockName);
        }
    }

    private function reconcile(int $id, ?int $buyer, ?string $sessionId, ?int $operatorRequestId): ?string
    {
        $row = $this->record($id);
        if (!$row || !in_array($row['status'], self::ACTIVE, true)
            || ($buyer !== null && $row['status'] === 'review')
        ) {
            return null;
        }
        $row['session_id'] ??= $sessionId;
        // A reviewed payment can only proceed by retrieving a recorded session or a signed event's session.
        if ($row['session_id'] === null && ($operatorRequestId !== null || $row['status'] === 'review')) {
            return null;
        }
        try {
            return $this->settle($id, $row, $buyer, $operatorRequestId);
        } catch (LocalizedException | \Stripe\Exception\AuthenticationException
            | \Stripe\Exception\InvalidRequestException $exception
        ) {
            // Keep inventory protected. A corrected configuration or a verified event can recover the order.
            $this->requests->connection()->update($this->requests->table(self::TABLE), [
                'status' => 'review',
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'next_at' => gmdate('Y-m-d H:i:s', time() + 21600),
            ], ['order_id = ?' => $id, 'status IN (?)' => self::ACTIVE]);
            throw $exception;
        }
    }

    private function settle(int $id, array $row, ?int $buyer, ?int $operatorRequestId): ?string
    {
        $order = $this->load($row, $buyer);
        $requestId = (int)$order->getData('kramkit_rfq_id');
        if ($operatorRequestId !== null && $requestId !== $operatorRequestId) {
            throw new LocalizedException(__('The order and quote request do not match.'));
        }
        $currency = (string)$order->getOrderCurrencyCode();
        $amount = Protocol::cents($currency, (string)$order->getGrandTotal());
        $session = $this->gateway->session($row, $requestId, $amount, $currency);
        Protocol::status($session, $row, $amount, $currency);
        return $this->requests->transaction(function ($db) use ($id, $buyer, $session, $amount, $currency, $requestId) {
            $record = $this->record($id, true);
            if (!$record || !in_array($record['status'], self::ACTIVE, true)) {
                return null;
            }
            $status = Protocol::status($session, $record, $amount, $currency);
            $db->fetchOne($db->select()->from($this->requests->table('sales_order'), 'entity_id')
                ->where('entity_id = ?', $id)->forUpdate(true));
            $order = $this->load($record, $buyer);
            if ($requestId !== (int)$order->getData('kramkit_rfq_id') || $currency !== $order->getOrderCurrencyCode()
                || $amount !== Protocol::cents($currency, (string)$order->getGrandTotal())
            ) {
                throw new LocalizedException(__('The order total has changed. Contact the store.'));
            }
            if ($status === 'paid') {
                $this->settlementScope->during($id, 'invoice', function () use ($order, $session): void {
                    $this->invoice($order, $session['payment_intent']);
                });
            } elseif ($status === 'expired') {
                $this->settlementScope->during($id, 'cancel', function () use ($order): void {
                    if (!$order->canCancel()) {
                        throw new LocalizedException(__('The unpaid order requires manual review.'));
                    }
                    $this->orders->save($order->cancel());
                });
            }
            $next = in_array($status, ['open', 'checking'], true) ? gmdate('Y-m-d H:i:s', time() + 300) : null;
            $db->update($this->requests->table(self::TABLE), [
                'session_id' => $session['id'], 'status' => $status,
                'updated_at' => gmdate('Y-m-d H:i:s'), 'next_at' => $next,
            ], ['order_id = ?' => $id]);
            return $status === 'open' && $buyer !== null ? Protocol::redirect($session['url'] ?? null, $session['id']) : null;
        });
    }

    private function invoice(Order $order, string $intent): void
    {
        if (!$order->canInvoice()) {
            throw new LocalizedException(__('The paid order requires manual review.'));
        }
        $payment = $order->getPayment();
        $payment->setTransactionId($intent);
        $payment->setIsTransactionClosed(true);
        $payment->registerCaptureNotification((float)$order->getGrandTotal());
        $this->orders->save($order);
        if (!$payment->getCreatedInvoice()
            || bccomp((string)$order->getTotalPaid(), (string)$order->getGrandTotal(), 4) !== 0
            || bccomp((string)$payment->getBaseAmountPaidOnline(), (string)$order->getBaseGrandTotal(), 4) !== 0
        ) {
            throw new LocalizedException(__('The invoice requires payment reconciliation.'));
        }
    }

    public function postpone(int $id): void
    {
        $this->requests->connection()->update($this->requests->table(self::TABLE), [
            'next_at' => gmdate('Y-m-d H:i:s', time() + 900),
        ], ['order_id = ?' => $id, 'next_at <= ?' => gmdate('Y-m-d H:i:s')]);
    }

    private function record(int $id, bool $lock = false): ?array
    {
        $db = $this->requests->connection();
        return $db->fetchRow($db->select()->from($this->requests->table(self::TABLE))
            ->where('order_id = ?', $id)->forUpdate($lock)) ?: null;
    }

    private function load(array $row, ?int $buyer): Order
    {
        $order = $this->factory->create();
        $this->resource->load($order, (int)$row['order_id']);
        if (!$order->getId() || !$order->getData('kramkit_rfq_id')
            || ($buyer !== null && (int)$order->getCustomerId() !== $buyer)
            || (int)$order->getStoreId() !== (int)$row['store_id']
            || $order->getState() !== Order::STATE_PENDING_PAYMENT
            || $order->getBaseCurrencyCode() !== $order->getOrderCurrencyCode()
            || $order->getPayment()->getMethod() !== Method::CODE
            || $order->hasInvoices()
            || bccomp((string)$order->getTotalDue(), (string)$order->getGrandTotal(), 4) !== 0
        ) {
            throw new LocalizedException(__('This order requires payment review. Contact the store.'));
        }
        return $order;
    }
}
