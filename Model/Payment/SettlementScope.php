<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Payment;

/** Allow one order transition while applying a verified server-side settlement result. */
class SettlementScope
{
    private ?int $orderId = null;
    private ?string $action = null;

    public function during(int $orderId, string $action, callable $operation): mixed
    {
        if ($orderId < 1 || !in_array($action, ['invoice', 'cancel'], true) || $this->orderId !== null) {
            throw new \LogicException('Invalid hosted payment settlement scope.');
        }
        $this->orderId = $orderId;
        $this->action = $action;
        try {
            return $operation();
        } finally {
            $this->orderId = null;
            $this->action = null;
        }
    }

    public function allows(int $orderId, string $action): bool
    {
        return $this->orderId === $orderId && $this->action === $action;
    }
}
