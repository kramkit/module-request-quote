<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Margin;

class Calculator
{
    private const AMOUNT_SCALE = 10;
    private const PERCENT_SCALE = 4;

    /** Use the same stored line revenue as publication and preserve the full extended catalog cost. */
    public function summarize(array $items, array $costs, array $offer, string $floor, string $currency): array
    {
        $lines = [];
        $totalCost = '0';
        $missingCosts = false;
        $belowFloor = false;
        foreach ($items as $item) {
            $id = (int)$item['item_id'];
            $unitCost = $costs[$id] ?? null;
            $cost = $unitCost === null ? null : bcmul($unitCost, $item['qty'], self::AMOUNT_SCALE);
            $line = $this->measure($cost, $offer['items'][$id]['row_total'] ?? null, $floor);
            $lines[$id] = ['unit_cost' => $unitCost] + $line;
            if ($cost === null) {
                $missingCosts = true;
            } else {
                $totalCost = bcadd($totalCost, $cost, self::AMOUNT_SCALE);
            }
            $belowFloor = $belowFloor || $line['below_floor'] === true;
        }
        $total = $this->measure($missingCosts ? null : $totalCost, $offer['subtotal'] ?? null, $floor);
        return [
            'currency' => $currency,
            'floor' => $floor,
            'items' => $lines,
            'total' => $total,
            'missing_costs' => $missingCosts,
            'below_floor' => $belowFloor || $total['below_floor'] === true,
        ];
    }

    private function measure(?string $cost, ?string $revenue, string $floor): array
    {
        $amount = ['cost' => $cost, 'revenue' => $revenue, 'profit' => null, 'percent' => null, 'below_floor' => null];
        if ($cost === null || $revenue === null) {
            return $amount;
        }

        $profit = bcsub($revenue, $cost, self::AMOUNT_SCALE);
        $scaledProfit = bcmul($profit, '100', self::AMOUNT_SCALE);
        $minimumProfit = bcmul($revenue, $floor, self::AMOUNT_SCALE);
        $amount['profit'] = $profit;
        $amount['percent'] = bcdiv($scaledProfit, $revenue, self::PERCENT_SCALE);
        // Compare the exact margin before formatting, including when the displayed percentages tie.
        $amount['below_floor'] = bccomp($scaledProfit, $minimumProfit, self::AMOUNT_SCALE) < 0;
        return $amount;
    }
}
