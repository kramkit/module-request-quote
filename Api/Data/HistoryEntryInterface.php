<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Api\Data;

interface HistoryEntryInterface
{
    /** @return int */
    public function getVersion(): int;

    /** @return string */
    public function getAction(): string;

    /** @return string */
    public function getMessage(): string;

    /** @return string */
    public function getCreatedAt(): string;

    /** @return string|null */
    public function getSubtotal(): ?string;

    /** @return string|null */
    public function getExpiresAt(): ?string;

    /** @return \KramKit\RequestQuote\Api\Data\CounterLineInterface[] */
    public function getCounterLines(): array;
}
