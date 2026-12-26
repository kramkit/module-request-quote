<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Api\Data;

/** A single committed negotiation revision. */
interface QuoteEventInterface
{
    /** @return string */
    public function getEventId(): string;

    /** @return int */
    public function getStoreId(): int;

    /** @return int */
    public function getRequestId(): int;

    /** @return int */
    public function getVersion(): int;

    /** @return string */
    public function getOccurredAt(): string;

    /** @return string */
    public function getActorType(): string;

    /** @return string */
    public function getAction(): string;

    /** @return string */
    public function getCurrency(): string;

    /** @return string|null */
    public function getSubtotal(): ?string;

    /** @return string|null */
    public function getExpiresAt(): ?string;

    /** @return int|null */
    public function getOrderId(): ?int;

    /** @return string|null */
    public function getOrderIncrementId(): ?string;

    /** @return int|null */
    public function getAcceptedVersion(): ?int;
}
