<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Guest\Challenge;
use KramKit\RequestQuote\Model\Guest\CodeMailer;
use KramKit\RequestQuote\Model\Guest\Limiter;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use PHPUnit\Framework\TestCase;

final class GuestChallengeTest extends TestCase
{
    private string $code = '';
    private array $row = [];
    private int $mutations = 0;

    public function testCodeIsHashedAndTheProofCanOnlyBeRedeemedOnce(): void
    {
        $challenge = $this->challenge();
        $issued = $challenge->issue(2, 0, 'buyer@example.test', null);
        self::assertNotNull($issued);
        self::assertMatchesRegularExpression('/^[0-9]{8}$/D', $this->code);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $this->row['code_hash']);
        self::assertNotSame($this->code, $this->row['code_hash']);
        self::assertNotSame($issued['token'], $this->row['challenge_hash']);

        $accept = static fn (AdapterInterface $db, string $email): int => $email === 'buyer@example.test' ? 13 : 99;
        self::assertSame(13, $challenge->redeem($issued['token'], 2, 0, $this->code, $accept));
        self::assertNull($challenge->redeem($issued['token'], 2, 0, $this->code, $accept));
    }

    public function testTooManyAttemptsConsumeTheChallengeEvenForMalformedCodes(): void
    {
        $challenge = $this->challenge();
        $issued = $challenge->issue(2, 0, 'buyer@example.test', null);
        $operation = static fn (): int => 13;
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            self::assertNull($challenge->redeem($issued['token'], 2, 0, ['invalid'], $operation));
            self::assertSame($attempt, $this->mutations);
        }
        self::assertSame([], $this->row);
        self::assertNull($challenge->redeem($issued['token'], 2, 0, $this->code, $operation));
    }

    public function testExpiredCodesAndRateLimitedDelivery(): void
    {
        $challenge = $this->challenge();
        $issued = $challenge->issue(2, 0, 'buyer@example.test', null);
        $this->row['expires_at'] = time();
        self::assertNull($challenge->redeem($issued['token'], 2, 0, $this->code, static fn (): int => 13));
        self::assertSame(0, $this->mutations);

        self::assertNull($this->challenge(false)->issue(2, 0, 'buyer@example.test', null));
        self::assertSame(0, $this->mutations);
    }

    public function testCleanupCapsBackloggedChallengesAndStopsAtTheEndOfExpiredBuckets(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('quoteIdentifier')->willReturnCallback(static fn (string $name): string => '`' . $name . '`');
        $deletes = [];
        $db->expects(self::exactly(5))->method('query')->willReturnCallback(
            static function (string $sql, array $bind) use (&$deletes): object {
                $deletes[] = [$sql, $bind];
                $affected = str_contains($sql, '`expires_at`') ? 500 : 27;
                return new class ($affected) {
                    public function __construct(private readonly int $affected)
                    {
                    }

                    public function rowCount(): int
                    {
                        return $this->affected;
                    }
                };
            }
        );
        $requests = $this->createStub(Requests::class);
        $requests->method('connection')->willReturn($db);
        $requests->method('table')->willReturnCallback(static fn (string $name): string => 'test_' . $name);
        $encryptor = $this->createStub(EncryptorInterface::class);
        $limiter = new Limiter($requests, $encryptor, $this->createStub(RemoteAddress::class));
        $challenge = new Challenge($requests, $encryptor, $limiter, $this->createStub(CodeMailer::class));

        $challenge->cleanup();

        $now = $deletes[0][1][0];
        self::assertSame(array_merge(array_fill(0, 4, [
            'DELETE FROM `test_kramkit_rfq_guest_challenge` WHERE `expires_at` <= ? ORDER BY `expires_at` LIMIT 500', [$now],
        ]), [[
            'DELETE FROM `test_kramkit_rfq_guest_rate` WHERE `window_start` <= ? ORDER BY `window_start` LIMIT 500', [$now - 3600],
        ]]), $deletes);
    }

    private function challenge(bool $available = true): Challenge
    {
        $db = $this->createStub(AdapterInterface::class);
        $query = $this->createStub(Select::class);
        $query->method('from')->willReturnSelf();
        $query->method('forUpdate')->willReturnSelf();
        $query->method('where')->willReturnSelf();
        $db->method('select')->willReturn($query);
        $db->method('insert')->willReturnCallback(function (string $table, array $row): int {
            $this->row = $row;
            return 1;
        });
        $db->method('fetchRow')->willReturnCallback(fn () => $this->row ?: false);
        $db->method('delete')->willReturnCallback(function (): int {
            ++$this->mutations;
            $this->row = [];
            return 1;
        });
        $db->method('update')->willReturnCallback(function (string $table, array $values): int {
            ++$this->mutations;
            $this->row = $values + $this->row;
            return 1;
        });
        $requests = $this->createStub(Requests::class);
        $requests->method('connection')->willReturn($db);
        $requests->method('table')->willReturnArgument(0);
        $requests->method('transaction')->willReturnCallback(static fn (callable $operation) => $operation($db));
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('hash')->willReturnCallback(static fn (string $value) => hash_hmac(
            'sha256',
            $value,
            'test-key'
        ));
        $limiter = $this->createStub(Limiter::class);
        $limiter->method('reserve')->willReturn($available);
        $mailer = $this->createMock(CodeMailer::class);
        $mailer->expects($available ? self::once() : self::never())->method('send')
            ->with(2, 'buyer@example.test', self::isString())
            ->willReturnCallback(function (int $store, string $email, string $code): bool {
                $this->code = $code;
                return true;
            });
        return new Challenge($requests, $encryptor, $limiter, $mailer);
    }
}
