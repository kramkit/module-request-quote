<?php

declare(strict_types=1);

namespace KramKit\RequestQuote\Block\Buyer;

use KramKit\RequestQuote\Model\Status;
use Magento\Framework\Phrase;
use Magento\Framework\View\Element\Template;

class QuotePage extends Template
{
    public function statusLabel(string $status): Phrase
    {
        return Status::label($status);
    }

    public function actionLabel(string $action): Phrase
    {
        return Status::actionLabel($action);
    }

    public function buyerActions(string $status): array
    {
        return Status::buyerActions($status);
    }

    public function getOrderUrl(int $orderId): string
    {
        return $this->getUrl('sales/order/view', ['order_id' => $orderId, '_secure' => true]);
    }

    public function checkoutAmount(string $amount, string $currency): string
    {
        if (bccomp($amount, bcadd($amount, '0', 2), 4) !== 0) {
            return (string)$this->amount($amount, $currency);
        }
        return $this->_storeManager->getStore()->getCurrentCurrency()->formatPrecision($amount, 2, [], false);
    }

    public function amount(string $amount, string $currency): Phrase
    {
        return __('%1 %2', $amount, $currency);
    }

    /**
     * Compare the last two offers in the request's version-ordered history.
     *
     * @return array{previous_version: int, latest_version: int, previous_subtotal: string, latest_subtotal: string,
     *     previous_prices: array<int, string>, difference: Phrase}|null
     */
    public function offerComparison(array $history, string $currency): ?array
    {
        $previous = $latest = null;
        foreach ($history as $event) {
            if ($event['action'] === 'offer' && $event['subtotal'] !== null) {
                $previous = $latest;
                $latest = $event;
            }
        }
        if ($previous === null) {
            return null;
        }

        $difference = bcsub($latest['subtotal'], $previous['subtotal'], 4);
        $description = match (bccomp($difference, '0', 4)) {
            -1 => __('%1 less than the previous offer', $this->amount(substr($difference, 1), $currency)),
            1 => __('%1 more than the previous offer', $this->amount($difference, $currency)),
            default => __('Same subtotal as the previous offer'),
        };

        return [
            'previous_version' => (int)$previous['version'],
            'latest_version' => (int)$latest['version'],
            'previous_subtotal' => $previous['subtotal'],
            'latest_subtotal' => $latest['subtotal'],
            'previous_prices' => $previous['prices'],
            'difference' => $description,
        ];
    }

    public function quantity(string $quantity): string
    {
        return str_contains($quantity, '.') ? rtrim(rtrim($quantity, '0'), '.') : $quantity;
    }

    public function utcDate(string $timestamp): Phrase
    {
        return __('%1 UTC', $timestamp);
    }

    public function dateTimeAttribute(string $timestamp): string
    {
        return str_replace(' ', 'T', $timestamp) . 'Z';
    }
}
