<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Observer;

use KramKit\RequestQuote\Model\Checkout\OrderGuard;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class VerifyOrder implements ObserverInterface
{
    public function __construct(private readonly OrderGuard $guard)
    {
    }

    public function execute(Observer $observer): void
    {
        $this->guard->beforePlacement($observer->getEvent()->getQuote(), $observer->getEvent()->getOrder());
    }
}
