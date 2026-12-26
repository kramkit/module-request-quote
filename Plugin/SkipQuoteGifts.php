<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Plugin;

use Magento\Quote\Model\Quote;

class SkipQuoteGifts
{
    /** Negotiated orders contain the agreed items and prices. */
    public function aroundActive(object $subject, callable $proceed, Quote $quote): array
    {
        if (!$quote->getIsActive() && (int)$quote->getData('kramkit_rfq_id') > 0) {
            return [];
        }

        return $proceed($quote);
    }
}
