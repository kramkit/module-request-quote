<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Api\Data;

interface EventPageInterface
{
    /** @return \KramKit\RequestQuote\Api\Data\QuoteEventInterface[] */
    public function getItems(): array;

    /** @return string|null */
    public function getNextAfter(): ?string;
}
