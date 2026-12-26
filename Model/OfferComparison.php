<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model;

use Magento\Framework\Exception\NoSuchEntityException;

class OfferComparison
{
    public function __construct(private readonly PrintableOffer $printable)
    {
    }

    public function build(array $request, mixed $first, mixed $second, string $storeName, string $now): array
    {
        $versions = [];
        foreach ($request['history'] as $event) {
            if ($event['action'] === 'offer' && $event['actor_type'] === 'seller') {
                $versions[] = (int)$event['version'];
            }
        }
        sort($versions, SORT_NUMERIC);
        $result = [
            'versions' => $versions,
            'offers' => [],
            'lines' => [],
            'delta' => null,
            'percent' => null,
            'selected' => [],
            'error' => false,
        ];
        if (count($versions) < 2 && $first === null && $second === null) {
            return $result;
        }
        if ($first === null && $second === null) {
            $first = $versions[count($versions) - 2];
            $second = end($versions);
        }
        foreach ([$first, $second] as $version) {
            if ((!is_string($version) && !is_int($version))
                || !preg_match('/^[1-9][0-9]*$/D', (string)$version)
                || !in_array((int)$version, $versions, true)
            ) {
                throw new NoSuchEntityException(__('Quote offer not found.'));
            }
        }
        $selected = [(int)$first, (int)$second];
        sort($selected, SORT_NUMERIC);
        $result['selected'] = $selected;
        if ($selected[0] === $selected[1]) {
            $result['error'] = true;
            return $result;
        }
        foreach ($selected as $version) {
            $result['offers'][] = $this->printable->build($request, $version, $storeName, $now);
        }
        $earlier = $result['offers'][0]['subtotal'];
        $result['delta'] = bcsub($result['offers'][1]['subtotal'], $earlier, 4);
        if (bccomp($earlier, '0', 4) !== 0) {
            // Calculate one extra decimal place, then round the absolute value half up.
            $rawPercent = bcdiv(bcmul($result['delta'], '100', 4), $earlier, 3);
            $magnitude = ltrim($rawPercent, '-');
            $rounded = bcadd($magnitude, '0.005', 2);
            $result['percent'] = str_starts_with($rawPercent, '-') && bccomp($rounded, '0', 2) !== 0
                ? '-' . $rounded : $rounded;
        }
        foreach ($result['offers'][0]['items'] as $index => $item) {
            $later = $result['offers'][1]['items'][$index];
            $lineDelta = bcsub($later['row_total'], $item['row_total'], 4);
            $result['lines'][] = [
                'earlier' => $item,
                'later' => $later,
                'changed' => bccomp($item['unit_price'], $later['unit_price'], 4) !== 0
                    || bccomp($lineDelta, '0', 4) !== 0,
                'delta' => $lineDelta,
                'signed_delta' => bccomp($lineDelta, '0', 4) === 0 ? '+0.0000' : self::signed($lineDelta, 4),
            ];
        }
        $result['signed_delta'] = self::signed($result['delta'], 4);
        $result['signed_percent'] = $result['percent'] === null ? null : self::signed($result['percent'], 2);
        return $result;
    }

    private static function signed(string $amount, int $scale): string
    {
        return (bccomp($amount, '0', $scale) > 0 ? '+' : '') . $amount;
    }
}
