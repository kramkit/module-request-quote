<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\NoSuchEntityException;

class Requests
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    public function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }

    /** A null scope is reserved for authorized sales staff. */
    public function select(?array $scope): Select
    {
        $select = $this->connection()->select()->from(['r' => $this->table('kramkit_rfq')], [
            'request_id', 'store_id', 'customer_id', 'status', 'currency', 'version', 'origin',
            'subtotal', 'created_at', 'updated_at', 'expires_at',
            'order_id', 'order_increment_id', 'order_version',
        ]);
        if ($scope !== null) {
            $select->where('r.store_id = ?', $scope['store_id']);
            if (isset($scope['guest_id'])) {
                $select->where('r.customer_id IS NULL')->where('r.guest_id = ?', $scope['guest_id']);
            } else {
                $select->where('r.customer_id = ?', $scope['customer_id']);
            }
        }
        return $select;
    }

    public function get(Select $select, int $id): array
    {
        $row = $this->connection()->fetchRow($select->where('r.request_id = ?', $id));
        if (!$row) {
            throw new NoSuchEntityException(__('Quote request not found.'));
        }
        return $row;
    }

    public function items(int $id): array
    {
        return $this->connection()->fetchAll(
            $this->connection()->select()->from($this->table('kramkit_rfq_item'))
                ->where('request_id = ?', $id)->order('item_id ASC')
        );
    }

    /** Serialize first saves, submissions and the rolling limit across sessions. */
    public function lockBuyer(int $customerId): void
    {
        $db = $this->connection();
        $owner = $db->fetchOne(
            $db->select()->from($this->table('customer_entity'), 'entity_id')
                ->where('entity_id = ?', $customerId)->forUpdate(true)
        );
        if (!$owner) {
            throw new NoSuchEntityException(__('Sign in again before requesting a quote.'));
        }
    }

    public function lockGuest(array $scope): void
    {
        $db = $this->connection();
        $row = $db->select()->from($this->table('kramkit_rfq_guest'), 'guest_id')
            ->where('guest_id = ?', $scope['guest_id'])->where('store_id = ?', $scope['store_id'])->forUpdate(true);
        if (!$db->fetchOne($row)) {
            throw new NoSuchEntityException(__('Verify your email again to continue.'));
        }
    }

    public function transaction(callable $operation): mixed
    {
        $db = $this->connection();
        $level = $db->getTransactionLevel();
        $db->beginTransaction();
        try {
            $result = $operation($db);
            $db->commit();
            return $result;
        } catch (\Throwable $exception) {
            while ($db->getTransactionLevel() > $level) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    public function record(
        bool $notify,
        int $id,
        int $version,
        string $actor,
        int $actorId,
        string $action,
        string $message,
        string $created,
        array $offer = [],
        ?string $expiry = null,
        array $feedback = []
    ): void {
        $this->connection()->insert($this->table('kramkit_rfq_event'), [
            'notify_at' => $notify ? $created : null,
            'notify_status' => $notify ? 'pending' : 'off',
            'request_id' => $id,
            'version' => $version,
            'actor_type' => $actor,
            'actor_id' => $actorId,
            'action' => $action,
            'message' => $message,
            'created_at' => $created,
            'counter_lines' => $feedback ? json_encode($feedback, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
            'amounts' => json_encode($offer['items'] ?? [], JSON_THROW_ON_ERROR),
            'subtotal' => $offer['subtotal'] ?? null,
            'expires_at' => $expiry,
        ]);
    }
}
