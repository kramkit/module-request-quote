<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Guest\Identity;
use Magento\Customer\Model\Session;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\NotFoundException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

final class GuestIdentityTest extends TestCase
{
    private array $sessionData = [];
    private int $storeId = 2;
    private int $customerId = 0;
    private string $sessionId = 'initial-session';
    private bool $enabled = true;

    public function testGuestGrantExpiresOnSessionRotationAndCanBeSignedOut(): void
    {
        $identity = $this->identity();
        $identity->setPending('challenge-a', time() + 10);
        self::assertSame('challenge-a', $identity->pending());
        $identity->grant(7);
        self::assertSame(['store_id' => 2, 'guest_id' => 7], $identity->scope());
        self::assertNull($identity->pending());

        $this->sessionId = 'another-session';
        self::assertFalse($identity->isVerified());
        $identity->grant(7);
        self::assertTrue($identity->isVerified());
        $identity->clear();
        $this->expectException(AuthorizationException::class);
        $identity->scope();
    }

    public function testIdentityAndChallengeAreIsolatedByStoreAndAuthentication(): void
    {
        $identity = $this->identity();
        $identity->grant(7);
        $this->storeId = 9;
        self::assertFalse($identity->isVerified());
        $this->storeId = 2;
        $this->customerId = 13;
        self::assertFalse($identity->isVerified());

        $identity->setPending('claim', time() + 10);
        self::assertSame('claim', $identity->pending());
        $this->customerId = 14;
        self::assertNull($identity->pending());
        $this->customerId = 0;
        self::assertNull($identity->pending());
    }

    public function testExpiredChallengeAndDisabledStore(): void
    {
        $identity = $this->identity();
        $identity->setPending('expired', time() - 1);
        self::assertNull($identity->pending());

        $this->enabled = false;
        $this->expectException(NotFoundException::class);
        $identity->isVerified();
    }

    private function identity(): Identity
    {
        $session = $this->createStub(Session::class);
        $session->method('getSessionId')->willReturnCallback(fn() => $this->sessionId);
        $session->method('isLoggedIn')->willReturnCallback(fn() => $this->customerId > 0);
        $session->method('getCustomerId')->willReturnCallback(fn() => $this->customerId);
        $session->method('getData')->willReturnCallback(fn(string $key) => $this->sessionData[$key] ?? null);
        $session->method('__call')->willReturnCallback(function (string $method, array $arguments) use ($session) {
            if ($method === 'setData') {
                $this->sessionData[$arguments[0]] = $arguments[1];
            } elseif ($method === 'unsetData') {
                unset($this->sessionData[$arguments[0]]);
            }
            return $session;
        });
        $session->method('regenerateId')->willReturnCallback(function () use ($session) {
            $this->sessionId .= '-regenerated';
            return $session;
        });
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturnCallback(fn() => $this->storeId);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $config = $this->createStub(Config::class);
        $config->method('guestEnabled')->willReturnCallback(fn() => $this->enabled);
        return new Identity($session, $stores, $config);
    }
}
