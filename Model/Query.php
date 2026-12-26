<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model;

use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;

class Query
{
    private const PAGE_SIZE = 20;

    public function __construct(
        private readonly Requests $requests,
        private readonly Access $access,
        private readonly Config $config,
        private readonly Guest\Identity $guest
    ) {
    }

    public function forBuyer(int $page): array
    {
        return $this->page($this->requests->select($this->access->buyer()), $page, gmdate('Y-m-d H:i:s'));
    }

    public function getForBuyer(int $id): array
    {
        return $this->detail($this->requests->select($this->access->buyer()), $id, false);
    }

    public function forGuest(int $page): array
    {
        return $this->page($this->requests->select($this->guest->scope()), $page, gmdate('Y-m-d H:i:s'));
    }

    public function getForGuest(int $id): array
    {
        return $this->detail($this->requests->select($this->guest->scope()), $id, false);
    }

    public function forAdmin(int $page, string $status, int $requestId, string $assignment = ''): array
    {
        $select = $this->adminSelect();
        if ($assignment === 'mine') {
            $select->where('h.owner_id = ?', $this->access->seller());
        } elseif ($assignment === 'unassigned') {
            $select->where('h.owner_id IS NULL');
        } elseif ($assignment !== '') {
            throw new LocalizedException(__('Choose a valid quote assignment.'));
        }
        $now = gmdate('Y-m-d H:i:s');
        if ($requestId > 0) {
            $select->where('r.request_id = ?', $requestId);
        }
        if ($status !== '') {
            if (!in_array($status, Status::all(), true)) {
                throw new LocalizedException(__('Choose a valid quote status.'));
            }
            $select->where('r.status = ?', $status === 'expired' ? 'offered' : $status);
            if ($status === 'expired') {
                $select->where('(r.expires_at IS NULL OR r.expires_at <= ?)', $now);
            } elseif ($status === 'offered') {
                $select->where('r.expires_at > ?', $now);
            }
        }
        return $this->page($select, $page, $now);
    }

    public function getForAdmin(int $id): array
    {
        return $this->detail($this->adminSelect(), $id, true);
    }

    private function adminSelect(): Select
    {
        $this->access->seller();
        return $this->requests->select(null)->joinLeft(
            ['c' => $this->requests->table('customer_entity')],
            'c.entity_id = r.customer_id',
            []
        )->joinLeft(
            ['g' => $this->requests->table('kramkit_rfq_guest')],
            'g.guest_id = r.guest_id AND g.store_id = r.store_id AND r.customer_id IS NULL',
            ['customer_email' => new \Zend_Db_Expr('COALESCE(c.email, g.email)')]
        )->joinLeft(
            ['p' => $this->requests->table('kramkit_rfq_payment')],
            'p.order_id = r.order_id AND p.store_id = r.store_id',
            ['card_status' => 'status']
        )->joinLeft(
            ['h' => $this->requests->table('kramkit_rfq_handoff')],
            'h.request_id = r.request_id',
            ['owner_id', 'handoff_revision' => 'revision']
        )->joinLeft(
            ['owner' => $this->requests->table('admin_user')],
            'owner.user_id = h.owner_id',
            ['owner_username' => 'username']
        );
    }

    private function page(Select $select, int $page, string $now): array
    {
        $db = $this->requests->connection();
        $count = (clone $select)->reset(Select::COLUMNS)->columns(new \Zend_Db_Expr('COUNT(*)'));
        $total = (int)$db->fetchOne($count);
        $page = max(1, $page);
        $rows = $page > ceil($total / self::PAGE_SIZE) ? [] : $db->fetchAll(
            $select->order(['r.updated_at DESC', 'r.request_id DESC'])->limitPage($page, self::PAGE_SIZE)
        );
        foreach ($rows as &$row) {
            $row['status'] = Status::effective($row['status'], $row['expires_at'], $now);
        }
        return ['rows' => $rows, 'total' => $total, 'page_size' => self::PAGE_SIZE];
    }

    private function detail(Select $select, int $id, bool $admin): array
    {
        $row = $this->requests->get($select, $id);
        $row['status'] = Status::effective($row['status'], $row['expires_at'], gmdate('Y-m-d H:i:s'));
        $db = $this->requests->connection();
        // Item snapshots never change. Limit the journal to the revision that was read above.
        $history = $db->fetchAll(
            $db->select()->from($this->requests->table('kramkit_rfq_event'))
                ->where('request_id = ?', $id)->where('version <= ?', (int)$row['version'])->order('version ASC')
        );
        $latest = [];
        $activeCounter = [];
        foreach ($history as &$event) {
            $amounts = json_decode($event['amounts'], true, 16, JSON_THROW_ON_ERROR);
            $event['counter_lines'] = json_decode($event['counter_lines'] ?? '[]', true, 8, JSON_THROW_ON_ERROR);
            if ($row['status'] === 'countered' && $event['action'] === 'counter'
                && (int)$event['version'] === (int)$row['version']
            ) {
                $activeCounter = $event['counter_lines'];
            }
            unset($event['amounts'], $event['notify_at'], $event['notify_status'], $event['notify_attempts']);
            if (!$admin) {
                unset($event['actor_id']);
            }
            $event['prices'] = [];
            foreach ($amounts as $itemId => $amount) {
                $event['prices'][$itemId] = $amount['unit_price'];
            }
            if ($amounts) {
                $latest = $amounts;
            }
        }
        $row['checkout_enabled'] = $this->config->checkoutEnabled((int)$row['store_id']);
        $row['history'] = $history;
        $row['items'] = $this->requests->items($id);
        foreach ($row['items'] as &$item) {
            unset($item['selection']);
            $feedback = $activeCounter[$item['item_id']] ?? [];
            $item['counter_price'] = $feedback['unit_price'] ?? null;
            $item['counter_note'] = $feedback['note'] ?? null;
            $item += $latest[$item['item_id']] ?? ['unit_price' => null, 'row_total' => null];
        }
        return $row;
    }
}
