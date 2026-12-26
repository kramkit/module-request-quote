<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Api;

use KramKit\RequestQuote\Api\Data\LineInterface;

class Line implements LineInterface
{
    public function __construct(private readonly array $row)
    {
    }

    public function getItemId(): ?int
    {
        return isset($this->row['item_id']) ? (int)$this->row['item_id'] : null;
    }

    public function getProductId(): int
    {
        return (int)$this->row['product_id'];
    }

    public function getSku(): string
    {
        return $this->row['sku'];
    }

    public function getName(): string
    {
        return $this->row['name'];
    }

    public function getOptions(): string
    {
        return $this->row['options'];
    }

    public function getQty(): string
    {
        return $this->row['qty'];
    }

    public function getUnitPrice(): ?string
    {
        return $this->row['unit_price'] ?? null;
    }

    public function getRowTotal(): ?string
    {
        return $this->row['row_total'] ?? null;
    }

    public function getTargetPrice(): ?string
    {
        return $this->row['target_price'] ?? null;
    }

    public function getBuyerNote(): ?string
    {
        return $this->row['buyer_note'] ?? null;
    }
}
