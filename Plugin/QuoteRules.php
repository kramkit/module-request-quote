<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Plugin;

use Magento\Quote\Model\Quote\Address;
use Magento\SalesRule\Model\ResourceModel\Rule\Collection;
use Magento\SalesRule\Model\ResourceModel\Rule\CollectionFactory;
use Magento\SalesRule\Model\Validator;

class QuoteRules
{
    private ?Collection $empty = null;

    public function __construct(private readonly CollectionFactory $collections)
    {
    }

    /** Per-item no_discount alone does not exclude shipping discounts or free shipping rules. */
    public function aroundGetRules(Validator $subject, callable $proceed, ?Address $address = null)
    {
        if (!$address?->getQuote()?->getData('kramkit_rfq_id')) {
            return $proceed($address);
        }
        if ($this->empty === null) {
            $this->empty = $this->collections->create();
            $this->empty->getSelect()->where('1 = 0');
        }
        return $this->empty;
    }
}
