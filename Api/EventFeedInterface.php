<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Api;

use KramKit\RequestQuote\Api\Data\EventPageInterface;

interface EventFeedInterface
{
    /**
     * Read committed negotiations in a fixed, half-open UTC window for the selected store.
     *
     * @param int $from Inclusive Unix timestamp in seconds.
     * @param int $until Exclusive Unix timestamp in seconds.
     * @param string $after Continuation returned by the preceding page for this window.
     * @param int $limit Page size from 1 to 200.
     * @return \KramKit\RequestQuote\Api\Data\EventPageInterface
     */
    public function getEvents(int $from, int $until, string $after = '', int $limit = 100): EventPageInterface;
}
