<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Api;

use KramKit\RequestQuote\Api\Data\CartPreviewInterface;

class CartPreview implements CartPreviewInterface
{
    public function __construct(
        private readonly string $currency,
        private readonly string $fingerprint,
        private readonly array $items
    ) {
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    public function getItems(): array
    {
        return array_map(static fn (array $row): Line => new Line($row), $this->items);
    }
}
