<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Admin;

use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Margin\Calculator;
use KramKit\RequestQuote\Model\Margin\Guard;
use KramKit\RequestQuote\Model\OfferCalculator;
use Magento\Framework\Exception\LocalizedException;

class MarginPricePreview
{
    public function __construct(
        private readonly Config $config,
        private readonly Guard $margin,
        private readonly Calculator $marginCalculator,
        private readonly OfferCalculator $offers
    ) {
    }

    public function prices(array $request, array $items, array $prices): array
    {
        $margin = $this->margin->preview($request, []);
        if ($margin === null) {
            throw new LocalizedException(__('The minimum margin preview is unavailable for this request.'));
        }
        if ($margin['missing_costs']) {
            throw new LocalizedException(__('Every line needs a verifiable catalog cost to preview minimum prices.'));
        }

        $checkout = $this->config->checkoutEnabled((int)$request['store_id']);
        $headroom = bcmul(bcsub('100', $margin['floor'], 4), '10000', 0);
        foreach ($items as $item) {
            $id = $item['item_id'];
            $prices[$id] = $this->linePrice(
                $item['qty'],
                $prices[$id],
                $margin['items'][$id]['cost'],
                $headroom,
                $checkout
            );
        }

        $offer = $this->offers->calculate($items, $prices);
        if ($checkout) {
            $this->offers->requireCheckoutPrecision($offer);
        }
        $costs = array_map(static fn (array $line): string => $line['unit_cost'], $margin['items']);
        $result = $this->marginCalculator->summarize($items, $costs, $offer, $margin['floor'], $request['currency']);
        if ($result['below_floor'] || $result['missing_costs']) {
            throw new LocalizedException(__('The minimum margin cannot be reached within the supported offer prices.'));
        }
        return $prices;
    }

    private function linePrice(string $qty, string $price, string $cost, string $headroom, bool $checkout): string
    {
        if (!preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D', $qty) || bccomp($qty, '0', 4) <= 0
            || ($price !== '' && (!preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D', $price)
                || bccomp($price, '0', 4) <= 0))
        ) {
            throw new LocalizedException(
                __('Enter positive unit prices with up to four decimal places or leave them blank.')
            );
        }

        $costUnits = bcmul($cost, '10000000000', 0);
        if ($headroom === '0' && $costUnits !== '0') {
            throw new LocalizedException(__('The minimum margin cannot be reached within the supported offer prices.'));
        }
        // Revenue is stored in ten-thousandths. At the floor, revenue units × headroom ≥ extended cost units.
        $revenue = $costUnits === '0' ? '1' : $this->ceilDivide($costUnits, $headroom);
        if ($checkout) {
            $revenue = bcmul($this->ceilDivide($revenue, '100'), '100', 0);
        }

        $quantity = bcmul($qty, '10000', 0);
        $units = $checkout ? '100' : '10000';
        // Half-up rounding first reaches this revenue at revenue minus half a stored unit.
        $threshold = bcsub(bcmul($revenue, $units, 0), bcdiv($units, '2', 0), 0);
        $minimum = $this->ceilDivide($threshold, $quantity);
        $current = $price === '' ? '0' : $this->ceilDivide(bcmul($price, '10000', 0), $checkout ? '100' : '1');
        $candidate = bccomp($minimum, $current, 0) > 0 ? $minimum : $current;
        if ($checkout) {
            $candidate = $this->checkoutPrice($candidate, $quantity);
        }
        if (bccomp($candidate, bcmul('100000000', $units, 0), 0) >= 0) {
            throw new LocalizedException(__('The minimum margin cannot be reached within the supported offer prices.'));
        }
        $scale = $checkout ? 2 : 4;
        $result = bcdiv($candidate, $units, $scale);
        return $price !== '' && bccomp($price, $result, 4) === 0 ? $price : $result;
    }

    private function checkoutPrice(string $cents, string $quantity): string
    {
        // A rounded line total is a whole cent when (price cents × quantity units + 50) mod 10,000 is below 100.
        // Only the remainder changes, and a multiple of 10,000 price cents always qualifies.
        $step = (int)bcmod($quantity, '10000', 0);
        $remainder = ((int)bcmod($cents, '10000', 0) * $step + 50) % 10000;
        $difference = 0;
        while ($remainder >= 100) {
            $remainder = ($remainder + $step) % 10000;
            $difference++;
        }
        return bcadd($cents, (string)$difference, 0);
    }

    private function ceilDivide(string $numerator, string $denominator): string
    {
        return bcdiv(bcadd($numerator, bcsub($denominator, '1', 0), 0), $denominator, 0);
    }
}
