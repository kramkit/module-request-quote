<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Guest;

use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Encryption\EncryptorInterface;

class Challenge
{
    private const LIFETIME = 600;
    private const MAX_ATTEMPTS = 5;
    private const TABLE = 'kramkit_rfq_guest_challenge';

    public function __construct(
        private readonly Requests $requests,
        private readonly EncryptorInterface $encryptor,
        private readonly Limiter $limiter,
        private readonly CodeMailer $mailer
    ) {
    }

    /** @return array{token:string,expires_at:int}|null */
    public function issue(int $storeId, int $customerId, string $email, ?string $prior): ?array
    {
        if (!$this->limiter->reserve($email)) {
            return null;
        }

        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $code = str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        $expiresAt = time() + self::LIFETIME;
        $db = $this->requests->connection();
        $table = $this->requests->table(self::TABLE);
        $db->insert($table, [
            'challenge_hash' => $hash,
            'store_id' => $storeId,
            'customer_id' => $customerId,
            'email' => $email,
            'code_hash' => $this->codeHash($hash, $code),
            'attempts' => 0,
            'expires_at' => $expiresAt,
        ]);

        if (!$this->mailer->send($storeId, $email, $code)) {
            $this->discard($token, $storeId, $customerId);
            return null;
        }
        if ($prior !== null) {
            $this->discard($prior, $storeId, $customerId);
        }
        return ['token' => $token, 'expires_at' => $expiresAt];
    }

    /** Consume the proof atomically with the operation it authorizes. */
    public function redeem(
        string $token,
        int $storeId,
        int $customerId,
        #[\SensitiveParameter] mixed $code,
        callable $operation
    ): ?int {
        $hash = hash('sha256', $token);
        $table = $this->requests->table(self::TABLE);
        $conditions = $this->conditions($token, $storeId, $customerId);
        return $this->requests->transaction(function (AdapterInterface $db) use (
            $table,
            $conditions,
            $hash,
            $code,
            $operation
        ): ?int {
            $query = $db->select()->from($table)->forUpdate(true);
            foreach ($conditions as $condition => $value) {
                $query->where($condition, $value);
            }
            $row = $db->fetchRow($query);
            if (!$row || (int)$row['expires_at'] <= time()) {
                return null;
            }
            if (is_string($code) && preg_match('/^[0-9]{8}$/D', $code)
                && hash_equals($row['code_hash'], $this->codeHash($hash, $code))
            ) {
                $db->delete($table, $conditions);
                return $operation($db, $row['email']);
            }

            $attempts = (int)$row['attempts'] + 1;
            if ($attempts >= self::MAX_ATTEMPTS) {
                $db->delete($table, $conditions);
            } else {
                $db->update($table, ['attempts' => $attempts], $conditions);
            }
            return null;
        });
    }

    public function discard(string $token, int $storeId, int $customerId): void
    {
        $this->requests->connection()->delete(
            $this->requests->table(self::TABLE),
            $this->conditions($token, $storeId, $customerId)
        );
    }

    public function cleanup(): void
    {
        $now = time();
        ExpiredRows::delete($this->requests, self::TABLE, 'expires_at', $now);
        $this->limiter->cleanup($now);
    }

    private function codeHash(string $hash, #[\SensitiveParameter] string $code): string
    {
        return $this->encryptor->hash('requestquote:guest:code:' . $hash . ':' . $code);
    }

    private function conditions(string $token, int $storeId, int $customerId): array
    {
        return ['challenge_hash = ?' => hash('sha256', $token), 'store_id = ?' => $storeId, 'customer_id = ?' => $customerId];
    }
}
