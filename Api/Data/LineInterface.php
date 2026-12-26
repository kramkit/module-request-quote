<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Api\Data;

interface LineInterface
{
    /** @return int|null */
    public function getItemId(): ?int;

    /** @return int */
    public function getProductId(): int;

    /** @return string */
    public function getSku(): string;

    /** @return string */
    public function getName(): string;

    /** @return string */
    public function getOptions(): string;

    /** @return string */
    public function getQty(): string;

    /** @return string|null */
    public function getUnitPrice(): ?string;

    /** @return string|null */
    public function getRowTotal(): ?string;

    /** @return string|null */
    public function getTargetPrice(): ?string;

    /** @return string|null */
    public function getBuyerNote(): ?string;
}
