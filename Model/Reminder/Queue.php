<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Reminder;

use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\DB\Adapter\AdapterInterface;

class Queue
{
    private const REQUESTS = 'kramkit_rfq';
    private const REMINDERS = 'kramkit_rfq_reminder';

    public function __construct(private readonly Requests $requests)
    {
    }

    /** Discover each current revision once using its store, status and due-date index. */
    public function due(int $storeId, string $status, string $now, int $hours, int $limit): array
    {
        $db = $this->requests->connection();
        $select = $db->select()->from($this->requests->table(self::REQUESTS), ['request_id', 'version'])
            ->where('store_id = ?', $storeId)->where('reminder_pending = ?', 1)->where('status = ?', $status);
        $timestamp = strtotime($now . ' UTC');
        if ($status === 'offered') {
            $cutoff = gmdate('Y-m-d H:i:s', $timestamp + $hours * 3600);
            $select->where('expires_at > ?', $now)->where('expires_at <= ?', $cutoff)->order('expires_at ASC');
        } else {
            $cutoff = gmdate('Y-m-d H:i:s', $timestamp - $hours * 3600);
            $select->where('updated_at <= ?', $cutoff)->order('updated_at ASC');
        }
        return $db->fetchAll($select->order('request_id ASC')->limit($limit));
    }

    public function retries(string $now, int $limit): array
    {
        $db = $this->requests->connection();
        $select = $db->select()->from($this->requests->table(self::REMINDERS), ['request_id', 'version', 'kind', 'attempts'])
            ->where('status = ?', 'pending')->where('next_at <= ?', $now)
            ->order(['next_at ASC', 'request_id ASC', 'version ASC', 'kind ASC'])->limit($limit);
        return $db->fetchAll($select);
    }

    /** Consume discovery and reserve the first attempt atomically. Older delivery records are authoritative. */
    public function reserveNew(int $id, int $version, string $kind): bool
    {
        return $this->requests->transaction(function (AdapterInterface $db) use ($id, $version, $kind): bool {
            $updated = $db->update($this->requests->table(self::REQUESTS), ['reminder_pending' => 0], [
                'request_id = ?' => $id, 'version = ?' => $version, 'reminder_pending = ?' => 1,
            ]);
            if ($updated !== 1) {
                return false;
            }
            $table = $this->requests->table(self::REMINDERS);
            $exists = $db->fetchOne($db->select()->from($table, 'request_id')->where('request_id = ?', $id)
                ->where('version = ?', $version)->where('kind = ?', $kind));
            if ($exists !== false) {
                return false;
            }
            $db->insert($table, ['request_id' => $id, 'version' => $version, 'kind' => $kind,
                'status' => 'sending', 'attempts' => 0, 'next_at' => null]);
            return true;
        });
    }

    public function reserveRetry(int $id, int $version, string $kind, int $attempts, string $now): bool
    {
        return $this->requests->connection()->update($this->requests->table(self::REMINDERS),
            ['status' => 'sending', 'next_at' => null], [
                'request_id = ?' => $id, 'version = ?' => $version, 'kind = ?' => $kind,
                'status = ?' => 'pending', 'attempts = ?' => $attempts, 'next_at <= ?' => $now,
            ]) === 1;
    }

    /** Read the current revision, recipient and preference in one statement before dispatch. */
    public function request(int $id, string $kind): ?array
    {
        $db = $this->requests->connection();
        $select = $db->select()->from(['r' => $this->requests->table(self::REQUESTS)], [
            'request_id', 'version', 'store_id', 'status', 'expires_at', 'updated_at', 'customer_id', 'guest_id',
        ])->where('r.request_id = ?', $id);
        if ($kind === 'buyer') {
            $select->joinLeft(['g' => $this->requests->table('kramkit_rfq_guest')],
                'g.guest_id = r.guest_id AND g.store_id = r.store_id', [])
                ->joinLeft(['c' => $this->requests->table('customer_entity')], 'c.entity_id = r.customer_id', [])
                ->joinLeft(['p' => $this->requests->table('kramkit_rfq_reminder_pref')],
                    'p.customer_id = r.customer_id AND p.store_id = r.store_id', [])
                ->columns([
                    'buyer_email' => new \Zend_Db_Expr('IF(r.guest_id IS NULL, c.email, g.email)'),
                    'buyer_enabled' => new \Zend_Db_Expr('IF(r.guest_id IS NULL, COALESCE(p.enabled, 1), COALESCE(g.reminders_enabled, 0))'),
                ]);
        }
        return $db->fetchRow($select) ?: null;
    }

    public function finish(int $id, int $version, string $kind, string $status, int $attempts, ?string $nextAt = null): void
    {
        $this->requests->connection()->update($this->requests->table(self::REMINDERS),
            ['status' => $status, 'attempts' => $attempts, 'next_at' => $nextAt],
            ['request_id = ?' => $id, 'version = ?' => $version, 'kind = ?' => $kind, 'status = ?' => 'sending']);
    }
}
