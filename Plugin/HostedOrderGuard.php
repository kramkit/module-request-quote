<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Plugin;

use KramKit\RequestQuote\Model\Payment\OrderProtection;
use Magento\Sales\Model\Order;

class HostedOrderGuard
{
    public function __construct(private readonly OrderProtection $protection)
    {
    }

    public function afterCanInvoice(Order $subject, bool $allowed): bool
    {
        return $allowed && !$this->protection->blocks($subject, 'invoice');
    }

    public function afterCanShip(Order $subject, bool $allowed): bool
    {
        return $allowed && !$this->protection->blocksShippingCapability($subject);
    }

    public function afterCanCancel(Order $subject, bool $allowed): bool
    {
        return $allowed && !$this->protection->blocks($subject, 'cancel');
    }

    public function afterCanHold(Order $subject, bool $allowed): bool
    {
        return $allowed && !$this->protection->blocks($subject, 'hold');
    }

    public function afterCanEdit(Order $subject, bool $allowed): bool
    {
        return $allowed && !$this->protection->blocks($subject, 'edit');
    }
}
