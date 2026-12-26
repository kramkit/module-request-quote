<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Api;

use KramKit\RequestQuote\Api\Data\CounterLineInterface;

class CounterLine implements CounterLineInterface
{
    private int $itemId = 0;
    private ?string $unitPrice = null;
    private ?string $note = null;

    public function getItemId(): int
    {
        return $this->itemId;
    }

    public function setItemId(int $itemId): CounterLineInterface
    {
        $this->itemId = $itemId;
        return $this;
    }

    public function getUnitPrice(): ?string
    {
        return $this->unitPrice;
    }

    public function setUnitPrice(?string $unitPrice): CounterLineInterface
    {
        $this->unitPrice = $unitPrice;
        return $this;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): CounterLineInterface
    {
        $this->note = $note;
        return $this;
    }
}
