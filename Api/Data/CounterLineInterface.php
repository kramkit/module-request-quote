<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Api\Data;

interface CounterLineInterface
{
    /** @return int */
    public function getItemId(): int;

    /**
     * @param int $itemId
     * @return $this
     */
    public function setItemId(int $itemId): self;

    /** @return string|null */
    public function getUnitPrice(): ?string;

    /**
     * @param string|null $unitPrice
     * @return $this
     */
    public function setUnitPrice(?string $unitPrice): self;

    /** @return string|null */
    public function getNote(): ?string;

    /**
     * @param string|null $note
     * @return $this
     */
    public function setNote(?string $note): self;
}
