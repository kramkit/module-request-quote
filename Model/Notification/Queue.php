<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Notification;

use KramKit\RequestQuote\Model\ResourceModel\Requests;

class Queue
{
    public const PENDING = 'pending';
    public const SENT = 'sent';
    public const SKIPPED = 'skipped';
    public const FAILED = 'failed';

    /**
     * Use the same table prefix and connection as the request journal.
     */
    public function __construct(private readonly Requests $requests)
    {
    }

    /**
     * List a bounded batch of due records, starting with the oldest scheduled attempt.
     *
     * @param string $now Current UTC datetime
     * @param int $limit
     * @return array<array{request_id: int|string, version: int|string}>
     */
    public function dueKeys(string $now, int $limit): array
    {
        $db = $this->requests->connection();

        return $db->fetchAll(
            $db->select()->from($this->requests->table('kramkit_rfq_event'), ['request_id', 'version'])
                ->where('notify_status = ?', self::PENDING)
                ->where('notify_at <= ?', $now)
                ->order(['notify_at ASC', 'request_id ASC', 'version ASC'])
                ->limit($limit)
        );
    }

    /**
     * Load the current request revision and recipient immediately before processing an event.
     *
     * @param int $requestId
     * @param int $version
     * @param string $now Current UTC datetime
     */
    public function loadDue(int $requestId, int $version, string $now): ?array
    {
        $db = $this->requests->connection();
        $row = $db->fetchRow(
            $db->select()->from(
                ['e' => $this->requests->table('kramkit_rfq_event')],
                ['request_id', 'version', 'actor_type', 'action', 'expires_at', 'notify_attempts']
            )->joinInner(
                ['r' => $this->requests->table('kramkit_rfq')],
                'r.request_id = e.request_id',
                ['store_id', 'guest_id', 'current_version' => 'version']
            )->joinLeft(
                ['c' => $this->requests->table('customer_entity')],
                'c.entity_id = r.customer_id',
                []
            )->joinLeft(
                ['g' => $this->requests->table('kramkit_rfq_guest')],
                'g.guest_id = r.guest_id AND g.store_id = r.store_id AND r.customer_id IS NULL',
                ['customer_email' => new \Zend_Db_Expr('COALESCE(c.email, g.email)')]
            )->where('e.request_id = ?', $requestId)
                ->where('e.version = ?', $version)
                ->where('e.notify_status = ?', self::PENDING)
                ->where('e.notify_at <= ?', $now)
        );

        return $row ?: null;
    }

    /**
     * Update only the still-pending attempt that this worker read.
     *
     * @param array $event
     * @param string $status
     * @param int $attempts
     * @param string|null $nextAt Next UTC datetime or null for a terminal outcome
     */
    public function record(array $event, string $status, int $attempts, ?string $nextAt = null): void
    {
        $this->requests->connection()->update(
            $this->requests->table('kramkit_rfq_event'),
            ['notify_status' => $status, 'notify_attempts' => $attempts, 'notify_at' => $nextAt],
            [
                'request_id = ?' => (int)$event['request_id'],
                'version = ?' => (int)$event['version'],
                'notify_status = ?' => self::PENDING,
                'notify_attempts = ?' => (int)$event['notify_attempts'],
            ]
        );
    }
}
