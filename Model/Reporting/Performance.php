<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Reporting;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Reminder\Settings;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;
use Zend_Db_Expr as Expression;

class Performance
{
    public const WINDOWS = [7, 30, 90];

    public function __construct(
        private readonly Access $access,
        private readonly Requests $requests,
        private readonly Settings $reminders,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function report(int $days, ?SummaryCache $cache = null, bool $refresh = false): array
    {
        $this->access->seller();
        if (!in_array($days, self::WINDOWS, true)) {
            throw new LocalizedException(__('Choose a valid reporting period.'));
        }
        $now = time();
        $hours = $this->replyHours();
        $calculate = fn(): array => $this->summary($days, $now, $hours);
        if ($cache === null) {
            $summary = $calculate();
            unset($summary['generated_at']);
        } else {
            $summary = $cache->resolve($days, $hours, $refresh, $calculate);
        }
        return $summary + $this->queues(time());
    }

    private function summary(int $days, int $now, string $hours): array
    {
        $nowUtc = gmdate('Y-m-d H:i:s', $now);
        $since = gmdate('Y-m-d H:i:s', $now - $days * 86400);
        $db = $this->requests->connection();
        $requests = $this->requestRollup($since, $nowUtc, $hours);
        $kept = $db->quoteInto('o.state <> ?', Order::STATE_CANCELED);
        $canceled = $db->quoteInto('o.state = ?', Order::STATE_CANCELED);
        $pending = $db->quoteInto('o.state = ?', Order::STATE_PENDING_PAYMENT);
        $activeOffer = $db->quoteInto("q.status = 'offered' AND q.expires_at > ?", $nowUtc);
        $firstWaiting = "q.origin <> 'sales' AND q.first_reply IS NULL AND q.status = 'submitted'";
        $firstCancelled = "q.origin <> 'sales' AND q.first_reply IS NULL AND q.status = 'cancelled'";
        $firstDue = 'TIMESTAMPADD(HOUR, q.reply_hours, q.created_at)';
        $firstOverdue = $db->quoteInto("$firstDue <= ?", $nowUtc);
        // Each joined table has at most one row per order, and the event rollup already has one row per request.
        $summary = $db->select()->from(['q' => $requests], [
            'store_id', 'currency', 'origin',
            'requests' => new Expression('COUNT(*)'),
            'reply_hours' => new Expression('MAX(q.reply_hours)'),
            'first_turns' => new Expression("COUNT(CASE WHEN q.origin <> 'sales' THEN 1 END)"),
            'replies' => new Expression('COUNT(q.first_reply)'),
            'minutes' => new Expression('AVG(TIMESTAMPDIFF(SECOND, q.created_at, q.first_reply)) / 60'),
            'first_on_time' => new Expression("COUNT(CASE WHEN q.first_reply <= $firstDue THEN 1 END)"),
            'first_waiting' => new Expression("COUNT(CASE WHEN $firstWaiting THEN 1 END)"),
            'first_overdue' => new Expression("COUNT(CASE WHEN $firstWaiting AND $firstOverdue THEN 1 END)"),
            'first_cancelled' => new Expression("COUNT(CASE WHEN $firstCancelled THEN 1 END)"),
            'counter_turns' => new Expression('SUM(q.counter_turns)'),
            'counter_replies' => new Expression('SUM(q.counter_replies)'),
            'counter_minutes' => new Expression('SUM(q.counter_seconds) / NULLIF(SUM(q.counter_replies), 0) / 60'),
            'counter_on_time' => new Expression('SUM(q.counter_on_time)'),
            'counter_waiting' => new Expression('SUM(q.counter_waiting)'),
            'counter_overdue' => new Expression('SUM(q.counter_overdue)'),
            'counter_cancelled' => new Expression('SUM(q.counter_cancelled)'),
            'offered' => new Expression('SUM(q.offers > 0)'),
            'revised' => new Expression('SUM(q.offers > 1)'),
            'orders' => new Expression('COUNT(q.order_id)'),
            'amount' => new Expression('SUM(CASE WHEN q.order_id IS NULL THEN 0 ELSE q.subtotal END)'),
            'canceled_orders' => new Expression("COUNT(CASE WHEN $canceled THEN 1 END)"),
            'kept_orders' => new Expression("COUNT(CASE WHEN $kept THEN 1 END)"),
            'kept_amount' => new Expression("SUM(CASE WHEN $kept THEN COALESCE(q.subtotal, 0) ELSE 0 END)"),
            'net_paid' => new Expression(
                "SUM(CASE WHEN $kept AND o.order_currency_code = q.currency"
                . ' THEN COALESCE(o.total_paid, 0) - COALESCE(o.total_refunded, 0) ELSE 0 END)'
            ),
            'open_offer_value' => new Expression("SUM(CASE WHEN $activeOffer THEN COALESCE(q.subtotal, 0) ELSE 0 END)"),
            'pending_payments' => new Expression(
                "COUNT(CASE WHEN $kept AND (p.status IN ('pending', 'open', 'checking')"
                . " OR (p.order_id IS NULL AND $pending)) THEN 1 END)"
            ),
            'payment_reviews' => new Expression("COUNT(CASE WHEN $kept AND p.status = 'review' THEN 1 END)"),
        ])->joinLeft(
            ['o' => $this->requests->table('sales_order')],
            'o.entity_id = q.order_id AND o.store_id = q.store_id',
            []
        )->joinLeft(
            ['p' => $this->requests->table('kramkit_rfq_payment')],
            'p.order_id = o.entity_id AND p.store_id = q.store_id',
            []
        )->group(['q.store_id', 'q.currency', 'q.origin'])->order(['q.store_id', 'q.currency', 'q.origin']);
        $rows = $db->fetchAll($summary);
        foreach ($rows as &$row) {
            $row['conversion'] = self::conversion((int)$row['orders'], (int)$row['requests']);
        }
        unset($row);
        return ['since' => $since, 'rows' => $rows, 'generated_at' => $now];
    }

    private function queues(int $now): array
    {
        $db = $this->requests->connection();
        $table = $this->requests->table('kramkit_rfq');
        $nowUtc = gmdate('Y-m-d H:i:s', $now);
        $open = $db->select()->from(['r' => $table], [
            'request_id', 'store_id', 'updated_at', 'expires_at', 'status',
        ])->joinLeft(
            ['h' => $this->requests->table('kramkit_rfq_handoff')],
            'h.request_id = r.request_id',
            []
        )->joinLeft(
            ['a' => $this->requests->table('admin_user')],
            'a.user_id = h.owner_id',
            ['owner' => 'username']
        )->limit(20);
        // Each status has its own index range. Merge at most 40 keys before joining owners.
        $slices = [];
        foreach (['submitted', 'countered'] as $status) {
            $slice = $db->select()->from($table, ['request_id', 'updated_at'])
                ->where('status = ?', $status)->order(['updated_at ASC', 'request_id ASC'])->limit(20);
            $slices[] = $db->select()->from(['slice' => $slice], ['request_id', 'updated_at']);
        }
        $candidates = $db->select()->union($slices, Select::SQL_UNION_ALL)
            ->order(['updated_at ASC', 'request_id ASC'])->limit(20);
        $waiting = (clone $open)->joinInner(['w' => $candidates], 'w.request_id = r.request_id', [])
            ->order(['w.updated_at ASC', 'w.request_id ASC']);
        $expiring = (clone $open)->where('r.status = ?', 'offered')
            ->where('r.expires_at > ?', $nowUtc)
            ->where('r.expires_at <= ?', gmdate('Y-m-d H:i:s', $now + 48 * 3600))
            ->order(['r.expires_at ASC', 'r.request_id ASC']);
        return [
            'waiting' => $db->fetchAll($waiting),
            'expiring' => $db->fetchAll($expiring),
        ];
    }

    private function requestRollup(string $since, string $nowUtc, string $hours): Select
    {
        $db = $this->requests->connection();
        $events = $this->requests->table('kramkit_rfq_event');
        $counter = "e.actor_type = 'buyer' AND e.action = 'counter'";
        $reply = "e.actor_type = 'seller' AND e.action IN ('offer', 'decline')";
        $nextReply = "n.actor_type = 'seller' AND n.action IN ('offer', 'decline')";
        $counterDue = "TIMESTAMPADD(HOUR, $hours, e.created_at)";
        $counterWaiting = "$counter AND n.version IS NULL AND r.status = 'countered' AND e.version = r.version";
        $counterOverdue = $db->quoteInto("$counterDue <= ?", $nowUtc);

        return $db->select()->from(['r' => $this->requests->table('kramkit_rfq')], [
            'request_id', 'store_id', 'origin', 'currency', 'created_at', 'subtotal', 'order_id', 'status', 'expires_at',
            'reply_hours' => new Expression($hours),
            'first_reply' => new Expression("MIN(CASE WHEN r.origin <> 'sales' AND $reply THEN e.created_at END)"),
            'offers' => new Expression("COUNT(CASE WHEN e.actor_type = 'seller' AND e.action = 'offer' THEN 1 END)"),
            'counter_turns' => new Expression("COUNT(CASE WHEN $counter THEN 1 END)"),
            'counter_replies' => new Expression("COUNT(CASE WHEN $nextReply THEN 1 END)"),
            'counter_seconds' => new Expression(
                "SUM(CASE WHEN $nextReply THEN TIMESTAMPDIFF(SECOND, e.created_at, n.created_at) ELSE 0 END)"
            ),
            'counter_on_time' => new Expression("COUNT(CASE WHEN $nextReply AND n.created_at <= $counterDue THEN 1 END)"),
            'counter_waiting' => new Expression("COUNT(CASE WHEN $counterWaiting THEN 1 END)"),
            'counter_overdue' => new Expression("COUNT(CASE WHEN $counterWaiting AND $counterOverdue THEN 1 END)"),
            'counter_cancelled' => new Expression("COUNT(CASE WHEN n.actor_type = 'buyer' AND n.action = 'cancel' THEN 1 END)"),
        ])->joinLeft(
            ['e' => $events],
            "e.request_id = r.request_id AND (($reply) OR ($counter))",
            []
        )->joinLeft(
            // The workflow records the reply or buyer cancellation in the next revision after a counteroffer.
            ['n' => $events],
            "n.request_id = IF($counter, e.request_id, NULL) AND n.version = e.version + 1",
            []
        )->where('r.created_at >= ?', $since)->group('r.request_id');
    }

    private function replyHours(): string
    {
        $fallback = $this->reminders->hours(0, 'sales');
        $cases = [];
        foreach ($this->stores->getStores() as $store) {
            $storeId = (int)$store->getId();
            $hours = $this->reminders->hours($storeId, 'sales');
            if ($hours !== $fallback) {
                $cases[] = sprintf('WHEN %d THEN %d', $storeId, $hours);
            }
        }
        return $cases ? 'CASE r.store_id ' . implode(' ', $cases) . " ELSE $fallback END" : (string)$fallback;
    }

    public static function conversion(int $orders, int $requests): string
    {
        return $requests > 0 ? number_format(100 * $orders / $requests, 1, '.', '') . '%' : '—';
    }
}
