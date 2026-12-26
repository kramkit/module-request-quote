<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Api;

use KramKit\RequestQuote\Api\Data\QuoteEventInterface;

class QuoteEvent implements QuoteEventInterface
{
    public function __construct(private readonly array $row)
    {
    }

    public function getEventId(): string
    {
        return $this->row['store_id'] . '-' . $this->row['request_id'] . '-' . $this->row['version'];
    }

    public function getStoreId(): int
    {
        return (int)$this->row['store_id'];
    }

    public function getRequestId(): int
    {
        return (int)$this->row['request_id'];
    }

    public function getVersion(): int
    {
        return (int)$this->row['version'];
    }

    public function getOccurredAt(): string
    {
        return $this->row['created_at'];
    }

    public function getActorType(): string
    {
        return $this->row['actor_type'];
    }

    public function getAction(): string
    {
        return $this->row['action'];
    }

    public function getCurrency(): string
    {
        return $this->row['currency'];
    }

    public function getSubtotal(): ?string
    {
        return $this->row['action'] === 'order' ? $this->row['ordered_amount'] : $this->row['subtotal'];
    }

    public function getExpiresAt(): ?string
    {
        return $this->row['expires_at'];
    }

    public function getOrderId(): ?int
    {
        return $this->row['action'] === 'order' ? (int)$this->row['order_id'] : null;
    }

    public function getOrderIncrementId(): ?string
    {
        return $this->row['action'] === 'order' ? $this->row['order_increment_id'] : null;
    }

    public function getAcceptedVersion(): ?int
    {
        return $this->row['action'] === 'order' ? (int)$this->row['order_version'] : null;
    }
}
