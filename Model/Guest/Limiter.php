<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Guest;

use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;

class Limiter
{
    private const WINDOW = 3600;
    private const EMAIL_LIMIT = 5;
    private const ADDRESS_LIMIT = 20;
    private const TABLE = 'kramkit_rfq_guest_rate';

    public function __construct(
        private readonly Requests $requests,
        private readonly EncryptorInterface $encryptor,
        private readonly RemoteAddress $remoteAddress
    ) {
    }

    public function reserve(string $email): bool
    {
        $address = $this->remoteAddress->getRemoteAddress();
        $packed = is_string($address) ? inet_pton($address) : false;
        if ($packed === false) {
            return false;
        }
        // Use the same key for IPv4 and IPv4-mapped addresses.
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $packed = substr($packed, 12);
        }

        $addressKey = $this->encryptor->hash('requestquote:guest:address:' . bin2hex($packed));
        $emailKey = $this->encryptor->hash('requestquote:guest:email:' . $email);
        $table = $this->requests->table(self::TABLE);
        $now = time();

        return $this->requests->transaction(function (AdapterInterface $db) use ($table, $addressKey, $emailKey, $now) {
            // Check the address first to cap the number of email keys one source can create.
            if (!$this->increment($db, $table, $addressKey, self::ADDRESS_LIMIT, $now)) {
                return false;
            }
            return $this->increment($db, $table, $emailKey, self::EMAIL_LIMIT, $now);
        });
    }

    public function cleanup(int $now): void
    {
        ExpiredRows::delete($this->requests, self::TABLE, 'window_start', $now - self::WINDOW);
    }

    private function increment(AdapterInterface $db, string $table, string $key, int $limit, int $now): bool
    {
        $db->insertOnDuplicate(
            $table,
            ['bucket_hash' => $key, 'window_start' => $now, 'attempts' => 0],
            ['bucket_hash']
        );
        $row = $db->fetchRow(
            $db->select()->from($table, ['window_start', 'attempts'])->where('bucket_hash = ?', $key)->forUpdate(true)
        );
        $expired = (int)$row['window_start'] <= $now - self::WINDOW;
        $attempts = $expired ? 0 : (int)$row['attempts'];
        if ($attempts >= $limit) {
            return false;
        }
        $db->update(
            $table,
            ['window_start' => $expired ? $now : (int)$row['window_start'], 'attempts' => $attempts + 1],
            ['bucket_hash = ?' => $key]
        );
        return true;
    }
}
