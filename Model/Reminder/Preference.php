<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Reminder;

use KramKit\RequestQuote\Model\ResourceModel\Requests;

class Preference
{
    public function __construct(private readonly Requests $requests)
    {
    }

    public function isEnabled(int $customerId, int $storeId): bool
    {
        $db = $this->requests->connection();
        $value = $db->fetchOne($db->select()->from($this->requests->table('kramkit_rfq_reminder_pref'), 'enabled')
            ->where('customer_id = ?', $customerId)->where('store_id = ?', $storeId));
        return $value === false || (bool)$value;
    }

    public function guestEnabled(int $guestId, int $storeId): bool
    {
        $db = $this->requests->connection();
        return (bool)$db->fetchOne($db->select()->from($this->requests->table('kramkit_rfq_guest'), 'reminders_enabled')
            ->where('guest_id = ?', $guestId)->where('store_id = ?', $storeId));
    }

    public function setGuestEnabled(int $guestId, int $storeId, bool $enabled): void
    {
        $this->requests->connection()->update($this->requests->table('kramkit_rfq_guest'),
            ['reminders_enabled' => (int)$enabled], ['guest_id = ?' => $guestId, 'store_id = ?' => $storeId]);
    }

    public function setEnabled(int $customerId, int $storeId, bool $enabled): void
    {
        $this->requests->connection()->insertOnDuplicate(
            $this->requests->table('kramkit_rfq_reminder_pref'),
            ['customer_id' => $customerId, 'store_id' => $storeId, 'enabled' => (int)$enabled],
            ['enabled']
        );
    }
}
