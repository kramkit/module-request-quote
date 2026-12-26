<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Api;

use KramKit\RequestQuote\Api\Data\HistoryEntryInterface;

class HistoryEntry implements HistoryEntryInterface
{
    public function __construct(private readonly array $row)
    {
    }

    public function getVersion(): int
    {
        return (int)$this->row['version'];
    }

    public function getAction(): string
    {
        return $this->row['action'];
    }

    public function getMessage(): string
    {
        return $this->row['message'];
    }

    public function getCreatedAt(): string
    {
        return $this->row['created_at'];
    }

    public function getSubtotal(): ?string
    {
        return $this->row['subtotal'];
    }

    public function getExpiresAt(): ?string
    {
        return $this->row['expires_at'];
    }

    public function getCounterLines(): array
    {
        $lines = [];
        foreach ($this->row['counter_lines'] ?? [] as $itemId => $row) {
            $line = new CounterLine();
            $line->setItemId((int)$itemId);
            $line->setUnitPrice($row['unit_price'] ?? null);
            $line->setNote($row['note'] ?? null);
            $lines[] = $line;
        }
        return $lines;
    }
}
