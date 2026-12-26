<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Api;

use KramKit\RequestQuote\Api\Data\RequestPageInterface;

class RequestPage implements RequestPageInterface
{
    public function __construct(
        private readonly array $rows,
        private readonly int $total,
        private readonly int $page,
        private readonly int $pageSize
    ) {
    }

    public function getItems(): array
    {
        return array_map(static fn (array $row): QuoteRequest => new QuoteRequest($row), $this->rows);
    }

    public function getTotal(): int
    {
        return $this->total;
    }

    public function getPage(): int
    {
        return $this->page;
    }

    public function getPageSize(): int
    {
        return $this->pageSize;
    }
}
