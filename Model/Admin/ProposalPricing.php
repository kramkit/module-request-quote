<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Admin;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

class ProposalPricing
{
    public function copyTargets(array $items, array $prices): array
    {
        return $this->copyBuyerPrices($items, $prices, 'target_price', __('The buyer did not enter any target prices.'));
    }

    public function copyCounterPrices(array $items, array $prices): array
    {
        return $this->copyBuyerPrices(
            $items,
            $prices,
            'counter_price',
            __('The latest buyer counteroffer has no unit prices.')
        );
    }

    private function copyBuyerPrices(array $items, array $prices, string $field, Phrase $emptyMessage): array
    {
        $found = false;
        foreach ($items as $item) {
            $price = $item[$field] ?? null;
            if (is_string($price) && $price !== '') {
                $prices[$item['item_id']] = $price;
                $found = true;
            }
        }
        if (!$found) {
            throw new LocalizedException($emptyMessage);
        }
        return $prices;
    }

    public function adjust(array $prices, mixed $percent, bool $checkoutEnabled): array
    {
        $percent = is_string($percent) ? trim($percent) : '';
        if (!preg_match('/^[+-]?[0-9]{1,4}(?:\.[0-9]{1,4})?$/D', $percent)
            || bccomp($percent, '-100', 4) <= 0
        ) {
            throw new LocalizedException(
                __('Enter a percentage greater than -100 and at most 9999.9999, with up to four decimal places.')
            );
        }

        $multiplier = bcdiv(bcadd('100', $percent, 4), '100', 6);
        $scale = $checkoutEnabled ? 2 : 4;
        $half = $checkoutEnabled ? '0.005' : '0.00005';
        $hasPrices = false;
        foreach ($prices as $id => $price) {
            if ($price === '') {
                continue;
            }
            if (!is_string($price) || !preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D', $price)
                || bccomp($price, '0', 4) <= 0
            ) {
                throw new LocalizedException(
                    __('Enter positive unit prices with up to four decimal places before applying a percentage.')
                );
            }
            // Keep the exact product before rounding to the quote's supported price precision.
            $adjusted = bcadd(bcmul($price, $multiplier, 10), $half, $scale);
            if (bccomp($adjusted, '0', $scale) <= 0 || bccomp($adjusted, '100000000', $scale) >= 0) {
                throw new LocalizedException(__('The percentage puts an item price outside the supported range.'));
            }
            $prices[$id] = $adjusted;
            $hasPrices = true;
        }
        if (!$hasPrices) {
            throw new LocalizedException(__('Enter at least one unit price to preview a percentage change.'));
        }
        return $prices;
    }
}
