<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Guest;

use KramKit\RequestQuote\Model\ResourceModel\Requests;

class ExpiredRows
{
    private const BATCH_SIZE = 500;
    private const MAX_BATCHES = 4;

    public static function delete(Requests $requests, string $table, string $column, int $cutoff): void
    {
        $db = $requests->connection();
        $table = $db->quoteIdentifier($requests->table($table));
        $column = $db->quoteIdentifier($column);
        $sql = "DELETE FROM $table WHERE $column <= ? ORDER BY $column LIMIT " . self::BATCH_SIZE;

        // Apply the cutoff in every delete so a concurrently refreshed throttle stays active.
        for ($batch = 0; $batch < self::MAX_BATCHES; ++$batch) {
            if ($db->query($sql, [$cutoff])->rowCount() < self::BATCH_SIZE) {
                break;
            }
        }
    }
}
