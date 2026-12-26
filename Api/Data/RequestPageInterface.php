<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Api\Data;

interface RequestPageInterface
{
    /** @return \KramKit\RequestQuote\Api\Data\RequestInterface[] */
    public function getItems(): array;

    /** @return int */
    public function getTotal(): int;

    /** @return int */
    public function getPage(): int;

    /** @return int */
    public function getPageSize(): int;
}
