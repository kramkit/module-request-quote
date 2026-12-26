<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Api;

use KramKit\RequestQuote\Api\Data\EventPageInterface;
use KramKit\RequestQuote\Api\EventFeedInterface;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class EventFeed implements EventFeedInterface
{
    private const CONFIG = 'kramkit_requestquote/general/event_feed';
    private const MAX_WINDOW = 31 * 86400;

    public function __construct(
        private readonly Requests $requests,
        private readonly Config $config,
        private readonly ScopeConfigInterface $settings,
        private readonly StoreManagerInterface $stores,
        private readonly UserContextInterface $users,
        private readonly AuthorizationInterface $acl
    ) {
    }

    public function getEvents(int $from, int $until, string $after = '', int $limit = 100): EventPageInterface
    {
        $store = $this->stores->getStore();
        $storeId = (int)$store->getId();
        $allowed = [UserContextInterface::USER_TYPE_ADMIN, UserContextInterface::USER_TYPE_INTEGRATION];
        if (!in_array($this->users->getUserType(), $allowed, true) || (int)$this->users->getUserId() < 1
            || !$this->acl->isAllowed('KramKit_RequestQuote::export_events')
            || !$storeId || !$store->getIsActive() || !$this->config->isEnabled($storeId)
            || !$this->settings->isSetFlag(self::CONFIG, ScopeInterface::SCOPE_STORE, $storeId)
        ) {
            throw new AuthorizationException(__('Quote event export is unavailable for this store view.'));
        }
        if ($limit < 1 || $limit > 200 || $from < 1 || $until <= $from
            || $until - $from > self::MAX_WINDOW || $until > time()
        ) {
            throw new InputException(__('Choose up to 31 past days and a page size between 1 and 200.'));
        }

        $db = $this->requests->connection();
        $query = $db->select()->from(['e' => $this->requests->table('kramkit_rfq_event')], [
            'request_id', 'version', 'action', 'actor_type', 'created_at', 'subtotal', 'expires_at',
        ])->joinInner(
            ['r' => $this->requests->table('kramkit_rfq')],
            'r.request_id = e.request_id',
            ['store_id', 'currency', 'order_id', 'order_increment_id', 'order_version', 'ordered_amount' => 'subtotal']
        )->where('r.store_id = ?', $storeId)
            ->where('e.created_at >= ?', gmdate('Y-m-d H:i:s', $from))
            ->where('e.created_at < ?', gmdate('Y-m-d H:i:s', $until));
        if ($after !== '') {
            [$timestamp, $id, $revision] = self::position($after, $storeId, $from, $until);
            $date = gmdate('Y-m-d H:i:s', $timestamp);
            $query->where(
                $db->quoteInto('e.created_at > ?', $date)
                . ' OR (' . $db->quoteInto('e.created_at = ?', $date)
                . ' AND (' . $db->quoteInto('e.request_id > ?', $id)
                . ' OR (' . $db->quoteInto('e.request_id = ?', $id)
                . ' AND ' . $db->quoteInto('e.version > ?', $revision) . ')))'
            );
        }
        $rows = $db->fetchAll($query->order(['e.created_at ASC', 'e.request_id ASC', 'e.version ASC'])->limit($limit + 1));
        $next = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $last = $rows[$limit - 1];
            $next = implode('-', [
                $storeId, $from, $until, strtotime($last['created_at'] . ' UTC'), $last['request_id'], $last['version'],
            ]);
        }
        return new EventPage($rows, $next);
    }

    /** Cursor values affect pagination only. Store scope and authorization are rechecked on every page. */
    private static function position(string $after, int $storeId, int $from, int $until): array
    {
        if (preg_match('/^[1-9][0-9]{0,9}(?:-[1-9][0-9]{0,9}){5}$/D', $after)) {
            [$scope, $start, $end, $time, $id, $version] = array_map('intval', explode('-', $after));
            if ($scope === $storeId && $start === $from && $end === $until
                && $time >= $from && $time < $until && $id <= 4294967295 && $version <= 4294967295
            ) {
                return [$time, $id, $version];
            }
        }
        throw new InputException(__('Use the continuation from the same store view and time window.'));
    }
}
