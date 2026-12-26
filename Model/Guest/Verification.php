<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Guest;

use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Verification
{
    public function __construct(
        private readonly Identity $identity,
        private readonly Challenge $challenge,
        private readonly Requests $requests,
        private readonly StoreManagerInterface $stores,
        private readonly Share $customerShare
    ) {
    }

    public function send(mixed $submittedEmail): void
    {
        $storeId = $this->identity->storeId();
        $customerId = $this->identity->customerId();
        if ($this->identity->isVerified()) {
            throw new LocalizedException(__('Sign out of guest requests to verify a different email.'));
        }

        if ($customerId === 0) {
            $email = $this->email($submittedEmail);
            if ($email === null) {
                throw new LocalizedException(__('Enter a valid email address.'));
            }
        } else {
            $email = $this->accountEmail($this->requests->connection(), $customerId, false);
            if ($email === null) {
                return;
            }
        }

        $issued = $this->challenge->issue($storeId, $customerId, $email, $this->identity->pending());
        if ($issued !== null) {
            $this->identity->setPending($issued['token'], $issued['expires_at']);
        }
    }

    /** Verify guest access or immediately claim matching requests for the authenticated customer. */
    public function confirm(#[\SensitiveParameter] mixed $code, mixed $submittedToken): ?int
    {
        $storeId = $this->identity->storeId();
        $customerId = $this->identity->customerId();
        $token = $this->identity->pending();
        if ($this->identity->isVerified() || $token === null || !is_string($submittedToken)
            || !hash_equals($token, $submittedToken)
        ) {
            return null;
        }

        $result = $this->challenge->redeem(
            $token,
            $storeId,
            $customerId,
            $code,
            function (AdapterInterface $db, string $email) use ($storeId, $customerId): ?int {
                if ($customerId === 0) {
                    $guest = $this->guestOwner($db, $storeId, $email, true);
                    return $guest === null ? null : (int)$guest['guest_id'];
                }

                // Lock the current account row and recheck the mailbox in the transfer transaction.
                $currentEmail = $this->accountEmail($db, $customerId, true);
                if ($currentEmail === null || !hash_equals($email, $currentEmail)) {
                    return null;
                }
                $guest = $this->guestOwner($db, $storeId, $email, false);
                if ($guest === null) {
                    return 0;
                }

                $claimed = (int)$db->update(
                    $this->requests->table('kramkit_rfq'),
                    [
                        'customer_id' => $customerId,
                        'guest_id' => null,
                        'submission_key' => new \Zend_Db_Expr("CONCAT('claimed:', request_id)"),
                    ],
                    ['store_id = ?' => $storeId, 'guest_id = ?' => (int)$guest['guest_id'], 'customer_id IS NULL']
                );
                // A transfer must never turn reminders back on for a buyer who opted out.
                if ($claimed > 0 && !$guest['reminders_enabled']) {
                    $db->insertOnDuplicate(
                        $this->requests->table('kramkit_rfq_reminder_pref'),
                        ['customer_id' => $customerId, 'store_id' => $storeId, 'enabled' => 0],
                        ['enabled']
                    );
                }
                return $claimed;
            }
        );
        if ($result !== null) {
            $this->identity->clearPending();
            if ($customerId === 0) {
                $this->identity->grant($result);
            }
        }
        return $result;
    }

    public function signOut(): void
    {
        $storeId = $this->identity->storeId();
        $token = $this->identity->pending();
        $this->identity->clear();
        if ($token !== null) {
            $this->challenge->discard($token, $storeId, $this->identity->customerId());
        }
    }

    private function guestOwner(AdapterInterface $db, int $storeId, string $email, bool $create): ?array
    {
        $table = $this->requests->table('kramkit_rfq_guest');
        if ($create) {
            $db->insertOnDuplicate(
                $table,
                ['store_id' => $storeId, 'email' => $email, 'created_at' => gmdate('Y-m-d H:i:s')],
                ['store_id']
            );
        }
        $row = $db->fetchRow(
            $db->select()->from($table, ['guest_id', 'email', 'reminders_enabled'])->where('store_id = ?', $storeId)
                ->where('email = ?', $email)->forUpdate(true)
        );
        return $row && hash_equals($row['email'], $email) ? $row : null;
    }

    private function accountEmail(AdapterInterface $db, int $id, bool $lock): ?string
    {
        $row = $db->fetchRow(
            $db->select()->from($this->requests->table('customer_entity'), ['email', 'website_id'])
                ->where('entity_id = ?', $id)->forUpdate($lock)
        );
        if (!$row || ($this->customerShare->isWebsiteScope()
            && (int)$row['website_id'] !== (int)$this->stores->getStore()->getWebsiteId())
        ) {
            return null;
        }
        return $this->email($row['email']);
    }

    private function email(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 1024) {
            return null;
        }
        $value = trim($value);
        $separator = strrpos($value, '@');
        if ($separator === false || $separator === 0 || $separator === strlen($value) - 1) {
            return null;
        }
        $domain = idn_to_ascii(substr($value, $separator + 1), IDNA_NONTRANSITIONAL_TO_ASCII);
        if ($domain === false) {
            return null;
        }
        $email = strtolower(substr($value, 0, $separator) . '@' . $domain);
        return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }
}
