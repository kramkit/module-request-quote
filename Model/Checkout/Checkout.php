<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Checkout;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;

class Checkout
{
    public function __construct(
        private readonly Access $access,
        private readonly Config $config,
        private readonly Requests $requests,
        private readonly CartBuilder $builder,
        private readonly Options $options,
        private readonly Confirmation $confirmation,
        private readonly Inventory $inventory,
        private readonly Placement $placement,
        private readonly \KramKit\RequestQuote\Model\Payment\Hosted $hosted,
        private readonly \KramKit\RequestQuote\Model\Payment\Gateway $gateway
    ) {
    }

    public function review(int $id, int $version, array $choices): array
    {
        [$quote, $review] = $this->builder->build($id, $version, $choices, false);
        if ($review['notice'] === ''
            && $review['choices']['payment_method'] === \KramKit\RequestQuote\Model\Payment\Method::CODE
            && !$this->gateway->ready((int)$review['request']['store_id'])
        ) {
            $review['notice'] = (string)__('Card payments are unavailable. Choose a different method or try again later.');
        }
        if ($review['notice'] === '') {
            $review['token'] = $this->confirmation->issue($this->builder->terms($quote, $review));
        }
        return $review;
    }

    public function place(int $id, int $version, array $choices, string $token, array $agreements): int
    {
        $scope = $this->access->buyer();
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new LocalizedException(__('Review the current offer before confirming your order.'));
        }
        $digest = hash('sha256', $token);
        $orderId = $this->linkedOrder($this->header($scope, $id), $digest);
        if ($orderId !== null) {
            return $orderId;
        }
        $operation = function (AdapterInterface $db) use (
            $scope, $id, $version, $choices, $token, $digest, $agreements
        ): array {
            $request = $this->header($scope, $id, true);
            $orderId = $this->linkedOrder($request, $digest);
            if ($orderId !== null) {
                return ['id' => $orderId];
            }
            [$quote, $review] = $this->builder->build($id, $version, $choices, true);
            $this->confirmation->validate($token, $this->builder->terms($quote, $review));
            $this->options->validateAgreements($review['agreements'], $agreements);
            $order = $this->placement->submit($quote, $review);
            $this->link($db, $request, $order, $digest);
            $this->hosted->register($order);
            return ['id' => (int)$order->getId(), 'quote' => $quote, 'order' => $order];
        };
        try {
            $this->confirmation->assertCurrent($token);
            $result = $this->inventory->protect(
                $scope['store_id'],
                $this->requests->items($id),
                fn(): array => $this->requests->transaction($operation)
            );
        } catch (\Throwable $exception) {
            // Another confirmation may commit while this request is waiting for inventory or rebuilding the cart.
            $orderId = $this->linkedOrder($this->header($scope, $id), $digest);
            if ($orderId !== null) {
                return $orderId;
            }
            throw $exception;
        }
        if (isset($result['order'])) {
            $this->placement->afterCommit($result['quote'], $result['order']);
        }
        return $result['id'];
    }

    private function header(array $scope, int $id, bool $lock = false): array
    {
        $select = $this->requests->select($scope)->columns('order_token_hash');
        if ($lock) {
            $select->forUpdate(true);
        }
        return $this->requests->get($select, $id);
    }

    private function linkedOrder(array $request, string $digest): ?int
    {
        if ($request['order_id'] === null) {
            return null;
        }
        if (!hash_equals((string)$request['order_token_hash'], $digest)) {
            throw new LocalizedException(__('An order already exists. Open this request to view it.'));
        }
        return (int)$request['order_id'];
    }

    private function link(AdapterInterface $db, array $request, Order $order, string $digest): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $version = (int)$request['version'];
        $event = [
            'request_id' => (int)$request['request_id'],
            'actor_type' => 'buyer',
            'actor_id' => (int)$request['customer_id'],
            'created_at' => $now,
            'message' => '',
            'amounts' => '[]',
        ];
        $journal = $this->requests->table('kramkit_rfq_event');
        if ($request['status'] === 'offered') {
            $db->insert($journal, $event + ['version' => ++$version, 'action' => 'accept']);
        }
        if ((int)$order->getData('kramkit_rfq_version') !== $version) {
            throw new LocalizedException(__('The accepted offer revision could not be verified.'));
        }
        $notify = $this->config->notificationsEnabled((int)$request['store_id']);
        $db->insert($journal, $event + [
            'version' => $version + 1,
            'action' => 'order',
            'notify_at' => $notify ? $now : null,
            'notify_status' => $notify ? 'pending' : 'off',
        ]);
        $changed = $db->update($this->requests->table('kramkit_rfq'), [
            'order_id' => (int)$order->getId(),
            'order_increment_id' => (string)$order->getIncrementId(),
            'order_version' => $version,
            'order_token_hash' => $digest,
            'version' => $version + 1,
            'status' => 'ordered',
            'updated_at' => $now,
        ], [
            'request_id = ?' => (int)$request['request_id'],
            'version = ?' => (int)$request['version'],
            'order_id IS NULL',
        ]);
        if ($changed !== 1) {
            throw new LocalizedException(__('The quote request has already changed. Review the latest version.'));
        }
    }
}
