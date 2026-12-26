<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Api\Data;

interface CartPreviewInterface
{
    /** @return string */
    public function getCurrency(): string;

    /** @return string */
    public function getFingerprint(): string;

    /** @return \KramKit\RequestQuote\Api\Data\LineInterface[] */
    public function getItems(): array;
}
