<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\ViewModel;

use Magento\Framework\Phrase;
use Magento\Framework\View\Element\Block\ArgumentInterface;

/** Compare the same set of lines, even when only part of a request has buyer targets. */
class Targets implements ArgumentInterface
{
    public function summarize(array $items, ?array $preview = null): ?array
    {
        $count = 0;
        $above = 0;
        $target = '0.0000';
        $offered = '0.0000';
        $complete = true;
        foreach ($items as $item) {
            if (!isset($item['target_price'])) {
                continue;
            }
            ++$count;
            $target = bcadd($target, $this->extend($item['qty'], $item['target_price']), 4);
            $price = $preview === null ? ($item['unit_price'] ?? null) : ($preview[$item['item_id']] ?? null);
            if (!is_string($price) || !preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D', $price)
                || bccomp($price, '0', 4) <= 0
            ) {
                $complete = false;
                continue;
            }
            $above += (int)(bccomp($price, $item['target_price'], 4) > 0);
            $offered = bcadd($offered, $this->extend($item['qty'], $price), 4);
        }
        return !$count ? null : [
            'count' => $count,
            'total' => count($items),
            'target' => $target,
            'offered' => $complete ? $offered : null,
            'delta' => $complete ? bcsub($offered, $target, 4) : null,
            'above' => $complete ? $above : null,
        ];
    }

    public function describe(array $summary, string $currency): Phrase
    {
        $target = __('Target for %1 of %2 lines: %3 %4.', $summary['count'], $summary['total'], $summary['target'], $currency);
        if ($summary['delta'] === null) {
            return $target;
        }
        $comparison = match (bccomp($summary['delta'], '0', 4)) {
            -1 => __('%1 %2 below target.', substr($summary['delta'], 1), $currency),
            1 => __('%1 %2 above target.', $summary['delta'], $currency),
            default => __('The combined amount matches the target.'),
        };
        return __(
            '%1 For the same lines: %2 %3. %4 Lines above the target unit price: %5.',
            $target,
            $summary['offered'],
            $currency,
            $comparison,
            $summary['above']
        );
    }

    private function extend(string $qty, string $price): string
    {
        return bcadd(bcmul($qty, $price, 8), '0.00005', 4);
    }
}
