<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Admin;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Reminder\Settings;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use KramKit\RequestQuote\Model\Status;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use Zend_Db_Expr as Expression;

class Inbox
{
    public const OVERDUE = 'overdue';
    public const EXPIRING = 'expiring';
    public const APPROVALS = 'approvals';
    public const PAYMENTS = 'payments';
    public const NEWEST = 'newest';
    public const OLDEST = 'oldest';

    private const PAGE_SIZE = 20;
    private const WAITING = ['submitted', 'countered'];
    private const UNRESOLVED = ['pending', 'open', 'checking', 'review'];

    public function __construct(
        private readonly Requests $requests,
        private readonly Access $access,
        private readonly Settings $reminders,
        private readonly StoreManagerInterface $stores,
        private readonly DateTime $clock
    ) {
    }

    public function storeNames(): array
    {
        $names = [];
        foreach ($this->stores->getStores() as $store) {
            $names[(int)$store->getId()] = $store->getName() . ' (' . $store->getCode() . ')';
        }
        return $names;
    }

    public function normalizeFilters(array $params, array $storeNames): array
    {
        $storeId = self::positiveInt($params['store_id'] ?? null, 65535);
        return [
            'queue' => self::option($params['queue'] ?? null, [
                self::OVERDUE, self::EXPIRING, self::PAYMENTS, self::APPROVALS,
            ]),
            'store_id' => isset($storeNames[$storeId]) ? $storeId : 0,
            'status' => self::option($params['status'] ?? null, Status::all()),
            'assignment' => self::option($params['assignment'] ?? null, ['mine', 'unassigned']),
            'request_id' => self::positiveInt($params['request_id'] ?? null, 4294967295),
            'sort' => self::option($params['sort'] ?? null, [self::NEWEST, self::OLDEST]),
        ];
    }

    public function hasApprovalQueue(array $storeNames): bool
    {
        return (bool)$this->access->approvalStores(array_keys($storeNames));
    }

    public function page(int $page, array $filters): array
    {
        $sellerId = $this->access->seller();
        $timestamp = $this->clock->gmtTimestamp();
        $now = gmdate('Y-m-d H:i:s', $timestamp);
        [$scope, $hours] = $this->scope($filters, $sellerId, $timestamp, $now);
        $db = $this->requests->connection();
        $total = (int)$db->fetchOne((clone $scope)->columns(new Expression('COUNT(*)')));
        $page = max(1, min($page, (int)ceil($total / self::PAGE_SIZE)));
        $rows = $total > 0 ? $this->fetchRows(
            $scope,
            $this->ordering($filters, $hours),
            self::PAGE_SIZE,
            ($page - 1) * self::PAGE_SIZE
        ) : [];
        return [
            'rows' => $this->formatRows($rows, $hours, $now),
            'total' => $total,
            'page_size' => self::PAGE_SIZE,
            'page_number' => $page,
        ];
    }

    /** @return array{rows: array, page_size: int, previous_cursor: ?string, next_cursor: ?string} */
    public function browse(array $filters, mixed $cursor = null): array
    {
        $sellerId = $this->access->seller();
        $timestamp = $this->clock->gmtTimestamp();
        $now = gmdate('Y-m-d H:i:s', $timestamp);
        [$scope, $hours] = $this->scope($filters, $sellerId, $timestamp, $now);
        $ordering = $this->ordering($filters, $hours);
        $context = hash('sha256', json_encode([$sellerId, $filters, $ordering], JSON_THROW_ON_ERROR));
        $boundary = self::decodeCursor($cursor, $context);
        $rows = [];
        $backward = $boundary !== null && $boundary['direction'] === 'previous';
        if ($boundary !== null) {
            $slice = clone $scope;
            $this->applyBoundary($slice, $ordering, $boundary);
            $rows = $this->fetchRows($slice, $ordering, self::PAGE_SIZE + 1, backward: $backward);
        }
        if (!$rows) {
            // A saved link can run past the available results when requests leave a live queue.
            $boundary = null;
            $backward = false;
            $rows = $this->fetchRows($scope, $ordering, self::PAGE_SIZE + 1);
        }

        $hasMore = count($rows) > self::PAGE_SIZE;
        if ($hasMore) {
            array_pop($rows);
        }
        if ($backward) {
            $rows = array_reverse($rows);
        }

        $hasPrevious = $backward ? $hasMore : $boundary !== null;
        $hasNext = $backward ? $boundary !== null : $hasMore;
        return [
            'rows' => $this->formatRows($rows, $hours, $now),
            'page_size' => self::PAGE_SIZE,
            'previous_cursor' => $hasPrevious ? self::encodeCursor('previous', $rows[0], $context) : null,
            'next_cursor' => $hasNext ? self::encodeCursor('next', $rows[array_key_last($rows)], $context) : null,
        ];
    }

    /** @return array{Select, array} */
    private function scope(array $filters, int $sellerId, int $timestamp, string $now): array
    {
        $scope = $this->requests->select(null)->reset(Select::COLUMNS);
        $this->applyFilters($scope, $filters, $sellerId, $now);

        $hours = [];
        if ($filters['queue'] === self::OVERDUE) {
            $storeIds = $filters['store_id'] ? [$filters['store_id']] : array_keys($this->storeNames());
            foreach ($storeIds as $storeId) {
                $hours[$storeId] = $this->reminders->hours($storeId, 'sales');
            }
            $this->applyOverdueFilter($scope, $hours, $timestamp);
        } elseif ($filters['queue'] === self::EXPIRING) {
            $scope->where('r.status = ?', 'offered')->where('r.expires_at > ?', $now)
                ->where('r.expires_at <= ?', gmdate('Y-m-d H:i:s', $timestamp + 48 * 3600));
        } elseif ($filters['queue'] === self::APPROVALS) {
            $stores = $this->access->approvalStores(array_keys($this->storeNames()));
            $scope->joinInner(
                ['d' => $this->requests->table('kramkit_rfq_draft')],
                'd.request_id = r.request_id AND d.request_version = r.version',
                []
            )->joinInner(
                ['a' => $this->requests->table('kramkit_rfq_approval')],
                'a.request_id = r.request_id AND a.request_version = r.version AND a.draft_revision = d.revision',
                []
            )->where('a.decision = ?', 'pending');
            if ($stores) {
                $scope->where('r.store_id IN (?)', $stores);
            } else {
                $scope->where('1 = 0');
            }
        } elseif ($filters['queue'] === self::PAYMENTS) {
            $scope->joinInner(
                ['p' => $this->requests->table('kramkit_rfq_payment')],
                'p.order_id = r.order_id AND p.store_id = r.store_id',
                []
            )->where('p.status IN (?)', self::UNRESOLVED);
        }

        return [$scope, $hours];
    }

    private function fetchRows(
        Select $scope,
        array $ordering,
        int $limit,
        ?int $offset = null,
        bool $backward = false
    ): array {
        [$sortAt, $direction, $sortRank] = $ordering;
        $direction = $backward ? ($direction === 'ASC' ? 'DESC' : 'ASC') : $direction;
        $rankDirection = $backward ? 'DESC' : 'ASC';
        $scope->columns(['request_id', 'sort_at' => new Expression($sortAt)]);
        if ($sortRank !== null) {
            $scope->columns(['sort_rank' => new Expression($sortRank)])->order('sort_rank ' . $rankDirection);
        }
        $scope->order(['sort_at ' . $direction, 'r.request_id ' . $direction])->limit($limit, $offset);
        $details = $this->details($scope)->columns(['sort_at'], 'q');
        if ($sortRank !== null) {
            $details->columns(['sort_rank'], 'q')->order('q.sort_rank ' . $rankDirection);
        }
        return $this->requests->connection()->fetchAll(
            $details->order(['q.sort_at ' . $direction, 'q.request_id ' . $direction])
        );
    }

    private function applyBoundary(Select $scope, array $ordering, array $boundary): void
    {
        [$sortAt, $direction, $sortRank] = $ordering;
        $backward = $boundary['direction'] === 'previous';
        $operator = ($direction === 'ASC') !== $backward ? '>' : '<';
        $db = $this->requests->connection();
        $dateBeyond = $db->quoteInto($sortAt . ' ' . $operator . ' ?', $boundary['sort_at']);
        $sameDate = $db->quoteInto($sortAt . ' = ?', $boundary['sort_at']);
        $idBeyond = $db->quoteInto('r.request_id ' . $operator . ' ?', $boundary['request_id']);
        $conditions = $dateBeyond . ' OR (' . $sameDate . ' AND ' . $idBeyond . ')';
        if ($sortRank !== null) {
            $rankOperator = $backward ? '<' : '>';
            $rankBeyond = $db->quoteInto($sortRank . ' ' . $rankOperator . ' ?', $boundary['sort_rank']);
            $sameRank = $db->quoteInto($sortRank . ' = ?', $boundary['sort_rank']);
            $conditions = $rankBeyond . ' OR (' . $sameRank . ' AND (' . $conditions . '))';
        }
        $scope->where($conditions);
    }

    private static function decodeCursor(mixed $cursor, string $context): ?array
    {
        if (!is_string($cursor) || !preg_match(
            '/\Av1\.(next|previous)\.([01])\.(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})\.([1-9]\d{0,9})\.([a-f0-9]{64})\z/',
            $cursor,
            $parts
        ) || $parts[5] !== $context) {
            return null;
        }
        [, $direction, $rank, $time, $id] = $parts;
        $requestId = self::positiveInt($id, 4294967295);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $time, new DateTimeZone('UTC'));
        if (!$requestId || $date === false || $date->format('Y-m-d\TH:i:s') !== $time) {
            return null;
        }
        return [
            'direction' => $direction,
            'sort_rank' => (int)$rank,
            'sort_at' => $date->format('Y-m-d H:i:s'),
            'request_id' => $requestId,
        ];
    }

    private static function encodeCursor(string $direction, array $row, string $context): string
    {
        return implode('.', [
            'v1', $direction, $row['sort_rank'] ?? 0, str_replace(' ', 'T', $row['sort_at']),
            $row['request_id'], $context,
        ]);
    }

    private function formatRows(array $rows, array $hours, string $now): array
    {
        foreach ($rows as &$row) {
            unset($row['sort_at'], $row['sort_rank']);
            $row['status'] = Status::effective($row['status'], $row['expires_at'], $now);
            $row['reply_due_at'] = null;
            if (in_array($row['status'], self::WAITING, true)) {
                $storeId = (int)$row['store_id'];
                $hours[$storeId] ??= $this->reminders->hours($storeId, 'sales');
                $row['reply_due_at'] = gmdate(
                    'Y-m-d H:i:s',
                    strtotime($row['updated_at'] . ' UTC') + $hours[$storeId] * 3600
                );
            }
        }
        unset($row);
        return $rows;
    }

    private function applyFilters(Select $scope, array $filters, int $sellerId, string $now): void
    {
        if ($filters['store_id'] > 0) {
            $scope->where('r.store_id = ?', $filters['store_id']);
        }
        if ($filters['request_id'] > 0) {
            $scope->where('r.request_id = ?', $filters['request_id']);
        }
        $status = $filters['status'];
        if ($status !== '') {
            $scope->where('r.status = ?', $status === 'expired' ? 'offered' : $status);
            if ($status === 'expired') {
                $scope->where('(r.expires_at IS NULL OR r.expires_at <= ?)', $now);
            } elseif ($status === 'offered') {
                $scope->where('r.expires_at > ?', $now);
            }
        }
        if ($filters['assignment'] !== '') {
            $scope->joinLeft(
                ['h' => $this->requests->table('kramkit_rfq_handoff')],
                'h.request_id = r.request_id',
                []
            );
            if ($filters['assignment'] === 'mine') {
                $scope->where('h.owner_id = ?', $sellerId);
            } else {
                $scope->where('h.owner_id IS NULL');
            }
        }
    }

    private function applyOverdueFilter(Select $scope, array $hours, int $now): void
    {
        $scope->where('r.status IN (?)', self::WAITING);
        $db = $this->requests->connection();
        $storeIdsByHours = [];
        foreach ($hours as $storeId => $limit) {
            $storeIdsByHours[$limit][] = $storeId;
        }
        $conditions = [];
        foreach ($storeIdsByHours as $limit => $storeIds) {
            $storeCondition = $db->quoteInto('r.store_id IN (?)', $storeIds);
            $cutoff = $db->quoteInto('r.updated_at <= ?', gmdate('Y-m-d H:i:s', $now - $limit * 3600));
            $conditions[] = '(' . $storeCondition . ' AND ' . $cutoff . ')';
        }
        $scope->where($conditions ? implode(' OR ', $conditions) : '1 = 0');
    }

    /** @return array{0:string, 1:string, 2:?string} */
    private function ordering(array $filters, array $hours): array
    {
        if ($filters['sort'] === self::NEWEST) {
            return ['r.updated_at', 'DESC', null];
        }
        if ($filters['sort'] === self::OLDEST) {
            return ['r.updated_at', 'ASC', null];
        }
        return match ($filters['queue']) {
            self::OVERDUE => [$this->replyDeadline($hours), 'ASC', null],
            self::EXPIRING => ['r.expires_at', 'ASC', null],
            self::APPROVALS => ['a.submitted_at', 'ASC', null],
            self::PAYMENTS => ['p.updated_at', 'ASC', "CASE WHEN p.status = 'review' THEN 0 ELSE 1 END"],
            default => ['r.updated_at', 'DESC', null],
        };
    }

    private function replyDeadline(array $hours): string
    {
        if (count(array_unique($hours)) <= 1) {
            // The same interval for each store preserves the ordering by last activity.
            return 'r.updated_at';
        }
        $cases = [];
        foreach ($hours as $storeId => $limit) {
            $cases[] = sprintf('WHEN %d THEN %d', $storeId, $limit);
        }
        return 'TIMESTAMPADD(HOUR, CASE r.store_id ' . implode(' ', $cases) . ' END, r.updated_at)';
    }

    private function details(Select $page): Select
    {
        return $this->requests->connection()->select()->from(['q' => $page], [])->joinInner(
            ['r' => $this->requests->table('kramkit_rfq')],
            'r.request_id = q.request_id',
            [
                'request_id', 'store_id', 'status', 'currency', 'subtotal', 'created_at', 'updated_at', 'expires_at',
                'order_id', 'order_increment_id', 'order_version',
            ]
        )->joinLeft(
            ['c' => $this->requests->table('customer_entity')],
            'c.entity_id = r.customer_id',
            []
        )->joinLeft(
            ['g' => $this->requests->table('kramkit_rfq_guest')],
            'g.guest_id = r.guest_id AND g.store_id = r.store_id AND r.customer_id IS NULL',
            ['customer_email' => new Expression('COALESCE(c.email, g.email)')]
        )->joinLeft(
            ['p' => $this->requests->table('kramkit_rfq_payment')],
            'p.order_id = r.order_id AND p.store_id = r.store_id',
            ['card_status' => 'status', 'card_updated_at' => 'updated_at', 'card_next_at' => 'next_at']
        )->joinLeft(
            ['h' => $this->requests->table('kramkit_rfq_handoff')],
            'h.request_id = r.request_id',
            ['owner_id']
        )->joinLeft(
            ['owner' => $this->requests->table('admin_user')],
            'owner.user_id = h.owner_id',
            ['owner_username' => 'username']
        );
    }

    private static function positiveInt(mixed $value, int $max): int
    {
        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]) ?: 0;
    }

    private static function option(mixed $value, array $allowed): string
    {
        return in_array($value, $allowed, true) ? $value : '';
    }
}
