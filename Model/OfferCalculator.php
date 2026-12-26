<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model;

use Magento\Framework\Exception\LocalizedException;

class OfferCalculator
{
    private const MAX_TOTAL = '9999999999999999.9999';

    /**
     * Calculate an offer from the requested items and submitted unit prices.
     *
     * @throws LocalizedException
     */
    public function calculate(array $items, array $prices): array
    {
        if (!$items || !array_is_list($items) || count($items) !== count($prices)) {
            throw new LocalizedException(__('Provide a price for each requested item.'));
        }

        $result = [];
        $subtotal = '0.0000';
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new LocalizedException(__('The requested items are invalid.'));
            }
            $id = $item['item_id'] ?? null;
            if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)
                || isset($result[$id]) || !array_key_exists($id, $prices)
            ) {
                throw new LocalizedException(__('Provide a price for each requested item.'));
            }

            $qty = $item['qty'] ?? null;
            $price = $prices[$id];
            if (!$this->isPositiveDecimal($qty) || !$this->isPositiveDecimal($price)) {
                throw new LocalizedException(
                    __('Enter a positive quantity and unit price with up to four decimal places.')
                );
            }

            $unitPrice = bcadd($price, '0', 4);
            $extended = bcmul($qty, $unitPrice, 8);
            // Adding half of the smallest stored unit implements half-up rounding for positive amounts.
            $rowTotal = bcadd($extended, '0.00005', 4);
            if (bccomp($rowTotal, '0', 4) <= 0) {
                throw new LocalizedException(__('Each item total must be at least 0.0001.'));
            }
            $subtotal = bcadd($subtotal, $rowTotal, 4);
            if (bccomp($subtotal, self::MAX_TOTAL, 4) > 0) {
                throw new LocalizedException(__('The offer subtotal exceeds the maximum supported amount.'));
            }
            $result[$id] = ['unit_price' => $unitPrice, 'row_total' => $rowTotal];
        }

        return ['items' => $result, 'subtotal' => $subtotal];
    }

    public function requireCheckoutPrecision(array $offer): void
    {
        foreach ($offer['items'] as $line) {
            if (bccomp($line['unit_price'], bcadd($line['unit_price'], '0', 2), 4) !== 0
                || bccomp($line['row_total'], bcadd($line['row_total'], '0', 2), 4) !== 0
            ) {
                throw new LocalizedException(
                    __('For order conversion, use unit prices and line totals with at most two decimal places.')
                );
            }
        }
    }

    private function isPositiveDecimal(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D', $value) === 1
            && bccomp($value, '0', 4) > 0;
    }
}
