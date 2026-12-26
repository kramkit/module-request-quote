<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model;

use Magento\Framework\Exception\LocalizedException;

/** Buyer feedback is a revision of the negotiation, never a mutation of the accepted prices. */
class CounterLines
{
    /** Ignore untouched optional HTML controls. Keep invalid data for explicit rejection. */
    public static function fromForm(mixed $rows): array
    {
        if (!is_array($rows) || count($rows) > 100) {
            throw new LocalizedException(__('Check the counteroffer items and try again.'));
        }
        $lines = [];
        foreach ($rows as $id => $row) {
            if (!is_array($row) || array_diff(array_keys($row), ['unit_price', 'note'])) {
                throw new LocalizedException(__('Check the counteroffer items and try again.'));
            }
            $price = $row['unit_price'] ?? '';
            $note = $row['note'] ?? '';
            if (is_string($price) && is_string($note) && trim($price) === '' && trim($note) === '') {
                continue;
            }
            $lines[] = ['item_id' => $id] + $row;
        }
        return $lines;
    }

    /** Validate membership against the immutable snapshot after locking the current request. */
    public static function validate(array $lines, array $items): array
    {
        if (!array_is_list($lines) || count($lines) > 100) {
            throw new LocalizedException(__('Send feedback for up to 100 items.'));
        }
        $known = array_fill_keys(array_column($items, 'item_id'), true);
        $result = [];
        foreach ($lines as $line) {
            if (!is_array($line) || array_diff(array_keys($line), ['item_id', 'unit_price', 'note'])) {
                throw new LocalizedException(__('Check the counteroffer items and try again.'));
            }
            $id = $line['item_id'] ?? null;
            if (!is_int($id) || $id < 1 || !isset($known[$id]) || isset($result[$id])) {
                throw new LocalizedException(__('Choose each item from this quote only once.'));
            }
            $price = $line['unit_price'] ?? '';
            if (!is_string($price)) {
                throw new LocalizedException(__('Enter a valid proposed unit price.'));
            }
            $price = trim($price);
            if ($price !== '' && (!preg_match('/^[0-9]{1,8}(\.[0-9]{1,4})?$/D', $price)
                || bccomp($price, '0', 4) <= 0)
            ) {
                throw new LocalizedException(__('Use a positive proposed price with up to four decimal places.'));
            }
            $note = $line['note'] ?? '';
            if (!is_string($note) || !mb_check_encoding($note, 'UTF-8')
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $note)
            ) {
                throw new LocalizedException(__('Use plain text for each item note.'));
            }
            $note = trim(str_replace(["\r\n", "\r"], "\n", $note));
            if (mb_strlen($note, 'UTF-8') > 500) {
                throw new LocalizedException(__('Use up to 500 characters per item note.'));
            }
            if (!preg_match('/[^\s\p{Cf}]/u', $note)) {
                $note = '';
            }
            if ($note === '' && $price === '') {
                throw new LocalizedException(__('Add a proposed price or a note for each selected item.'));
            }
            $result[$id] = [
                'unit_price' => $price === '' ? null : bcadd($price, '0', 4),
                'note' => $note === '' ? null : $note,
            ];
        }
        return $result;
    }
}
