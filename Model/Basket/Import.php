<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Basket;

use Magento\Framework\Exception\LocalizedException;

class Import
{
    private const MAX_ROWS = 100;
    private const MAX_BYTES = 131072;

    /** @return list<array{row: int, sku: string, qty: string, target_price: ?string}> */
    public function parse(string $text, bool $sale = false): array
    {
        if (strlen($text) > self::MAX_BYTES) {
            throw new LocalizedException(__('The pasted data is too large. Paste up to 100 product rows.'));
        }
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }

        $rows = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $index => $line) {
            if (trim($line, " \t") === '') {
                continue;
            }
            $row = $index + 1;
            if (count($rows) === self::MAX_ROWS) {
                throw new LocalizedException(__('Row %1 exceeds the limit of 100 product rows.', $row));
            }

            $columns = $this->columns($line, $row);
            $sku = $columns[0];
            if ($sku === '' || !mb_check_encoding($sku, 'UTF-8') || mb_strlen($sku) > 255
                || preg_match('/[\x00-\x1f\x7f]/', $sku)
            ) {
                throw new LocalizedException(__('Row %1 needs a valid SKU in its first column.', $row));
            }
            $qty = ($columns[1] ?? '') === '' ? '1' : $columns[1];
            $price = ($columns[2] ?? '') === '' ? null : $columns[2];
            if ($sale && (!isset($columns[1]) || $columns[1] === '' || $price === null || !$this->isAmount($price))) {
                throw new LocalizedException(__('Row %1 needs an SKU, quantity and positive offer unit price.', $row));
            }
            if (!$this->isAmount($qty)) {
                throw new LocalizedException(
                    __('Row %1 needs a positive quantity with up to eight whole digits and four decimal places.', $row)
                );
            }
            if ($price !== null && !$this->isAmount($price)) {
                throw new LocalizedException(
                    __('Row %1 needs a positive target price with up to eight whole digits and four decimal places.', $row)
                );
            }
            $rows[] = [
                'row' => $row,
                'sku' => $sku,
                'qty' => bcadd($qty, '0', 4),
                'target_price' => $price === null ? null : bcadd($price, '0', 4),
            ];
        }
        if (!$rows) {
            throw new LocalizedException(__('Paste at least one SKU to add products to the quote list.'));
        }
        return $rows;
    }

    private function columns(string $line, int $row): array
    {
        $error = __('Use up to three columns on row %1 with the SKU first, then quantity and unit price.', $row);
        if (strlen($line) > 4096) {
            throw new LocalizedException($error);
        }
        $delimiter = preg_match('/^(?: *"(?:[^"]|"")*" *|[^"\t]*)\t/', $line) ? "\t" : ',';
        $separator = preg_quote($delimiter, '/');
        $field = '(?:[ ]*"(?:[^"]|"")*"[ ]*|[^"' . $separator . ']*)';
        if (!preg_match('/^' . $field . '(?:' . $separator . $field . '){0,2}$/D', $line)) {
            throw new LocalizedException($error);
        }
        return array_map(static fn(string $value): string => trim($value, " \t"), str_getcsv($line, $delimiter, '"', ''));
    }

    private function isAmount(string $value): bool
    {
        return preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D', $value) && bccomp($value, '0', 4) > 0;
    }
}
