<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Plugin;

use KramKit\RequestQuote\Model\Payment\OrderProtection;
use Magento\Framework\Model\AbstractModel;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;

class HostedOrderResourceGuard
{
    public function __construct(private readonly OrderProtection $protection)
    {
    }

    public function beforeSave(OrderResource $subject, AbstractModel $order): void
    {
        if ($order instanceof Order) {
            $this->protection->assertCanSave($order);
        }
    }
}
