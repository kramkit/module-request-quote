<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Api;

use KramKit\RequestQuote\Api\Data\EventPageInterface;

class EventPage implements EventPageInterface
{
    public function __construct(private readonly array $rows, private readonly ?string $nextAfter)
    {
    }

    public function getItems(): array
    {
        return array_map(static fn(array $row): QuoteEvent => new QuoteEvent($row), $this->rows);
    }

    public function getNextAfter(): ?string
    {
        return $this->nextAfter;
    }
}
