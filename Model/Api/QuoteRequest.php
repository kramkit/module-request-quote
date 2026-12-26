<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Api;

use KramKit\RequestQuote\Api\Data\RequestInterface;
use KramKit\RequestQuote\Model\Status;

class QuoteRequest implements RequestInterface
{
    public function __construct(private readonly array $row)
    {
    }

    public function getRequestId(): int
    {
        return (int)$this->row['request_id'];
    }

    public function getStatus(): string
    {
        return $this->row['status'];
    }

    public function getOrigin(): string
    {
        return $this->row['origin'];
    }

    public function getCurrency(): string
    {
        return $this->row['currency'];
    }

    public function getVersion(): int
    {
        return (int)$this->row['version'];
    }

    public function getSubtotal(): ?string
    {
        return $this->row['subtotal'];
    }

    public function getCreatedAt(): string
    {
        return $this->row['created_at'];
    }

    public function getUpdatedAt(): string
    {
        return $this->row['updated_at'];
    }

    public function getExpiresAt(): ?string
    {
        return $this->row['expires_at'];
    }

    public function getItems(): array
    {
        return array_map(static fn (array $row): Line => new Line($row), $this->row['items'] ?? []);
    }

    public function getHistory(): array
    {
        return array_map(static fn (array $row): HistoryEntry => new HistoryEntry($row), $this->row['history'] ?? []);
    }

    public function getAvailableActions(): array
    {
        return array_values(array_intersect(Status::buyerActions($this->row['status']), BuyerRequests::RESPONSE_ACTIONS));
    }
}
