<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Config;

use Magento\Customer\Api\Data\GroupInterface;
use Magento\Customer\Model\Customer\Source\GroupSourceInterface;
use Magento\Framework\Data\OptionSourceInterface;

class Groups implements OptionSourceInterface
{
    public function __construct(private readonly GroupSourceInterface $groups)
    {
    }

    public function toOptionArray(): array
    {
        return array_values(array_filter(
            $this->groups->toOptionArray(),
            static fn(array $group): bool => (int)$group['value'] !== GroupInterface::CUST_GROUP_ALL
        ));
    }
}
