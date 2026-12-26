<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Api\Data;

interface RequestInterface
{
    /** @return int */
    public function getRequestId(): int;

    /** @return string */
    public function getStatus(): string;

    /** @return string */
    public function getOrigin(): string;

    /** @return string */
    public function getCurrency(): string;

    /** @return int */
    public function getVersion(): int;

    /** @return string|null */
    public function getSubtotal(): ?string;

    /** @return string */
    public function getCreatedAt(): string;

    /** @return string */
    public function getUpdatedAt(): string;

    /** @return string|null */
    public function getExpiresAt(): ?string;

    /** @return \KramKit\RequestQuote\Api\Data\LineInterface[] */
    public function getItems(): array;

    /** @return \KramKit\RequestQuote\Api\Data\HistoryEntryInterface[] */
    public function getHistory(): array;

    /** @return string[] */
    public function getAvailableActions(): array;
}
