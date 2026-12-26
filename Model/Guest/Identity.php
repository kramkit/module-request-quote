<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Guest;

use KramKit\RequestQuote\Model\Config;
use Magento\Customer\Model\Session;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\NotFoundException;
use Magento\Store\Model\StoreManagerInterface;

class Identity
{
    private const PENDING_KEY = 'kramkit_rfq_guest_challenge';
    private const VERIFIED_KEY = 'kramkit_rfq_guest_verified';
    private const ACCESS_LIFETIME = 1800;

    public function __construct(
        private readonly Session $session,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config
    ) {
    }

    public function storeId(): int
    {
        $storeId = (int)$this->stores->getStore()->getId();
        if (!$storeId || !$this->config->guestEnabled($storeId)) {
            throw new NotFoundException(__('Page not found.'));
        }
        return $storeId;
    }

    public function customerId(): int
    {
        return $this->session->isLoggedIn() ? (int)$this->session->getCustomerId() : 0;
    }

    /** @return array{store_id:int,guest_id:int} */
    public function scope(): array
    {
        if (!$this->isVerified()) {
            throw new AuthorizationException(__('Verify your email to open your guest quote requests.'));
        }
        $grant = $this->session->getData(self::VERIFIED_KEY);
        return ['store_id' => $grant['store_id'], 'guest_id' => $grant['guest_id']];
    }

    public function isVerified(): bool
    {
        $grant = $this->boundState(self::VERIFIED_KEY);
        return $grant !== null && $grant['customer_id'] === 0 && $grant['guest_id'] > 0;
    }

    public function pending(): ?string
    {
        return $this->boundState(self::PENDING_KEY)['challenge'] ?? null;
    }

    public function setPending(string $challenge, int $expiresAt): void
    {
        $this->session->setData(
            self::PENDING_KEY,
            $this->state($expiresAt) + ['challenge' => $challenge]
        );
    }

    public function clearPending(): void
    {
        $this->session->unsetData(self::PENDING_KEY);
    }

    public function grant(int $guestId): void
    {
        if ($guestId < 1 || $this->customerId() !== 0) {
            throw new AuthorizationException(__('Verify your email to open your guest quote requests.'));
        }

        $this->clear();
        $this->session->regenerateId();
        $this->session->setData(
            self::VERIFIED_KEY,
            $this->state(time() + self::ACCESS_LIFETIME) + ['guest_id' => $guestId]
        );
    }

    public function clear(): void
    {
        $this->clearPending();
        $this->session->unsetData(self::VERIFIED_KEY);
    }

    private function state(int $expiresAt): array
    {
        return [
            'store_id' => $this->storeId(),
            'customer_id' => $this->customerId(),
            'session' => $this->sessionHash(),
            'expires_at' => $expiresAt,
        ];
    }

    private function boundState(string $key): ?array
    {
        $storeId = $this->storeId();
        $state = $this->session->getData($key);
        if (!is_array($state)
            || ($state['store_id'] ?? null) !== $storeId
            || ($state['customer_id'] ?? null) !== $this->customerId()
            || ($state['expires_at'] ?? 0) <= time()
            || !is_string($state['session'] ?? null)
            || !hash_equals($state['session'], $this->sessionHash())
        ) {
            return null;
        }
        return $state;
    }

    private function sessionHash(): string
    {
        return hash('sha256', (string)$this->session->getSessionId());
    }
}
