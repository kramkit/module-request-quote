<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

class Status
{
    private const BUYER = [
        'submitted' => ['cancel' => 'cancelled'],
        'offered' => ['accept' => 'accepted', 'counter' => 'countered', 'decline' => 'declined'],
        'countered' => ['cancel' => 'cancelled'],
        'expired' => ['cancel' => 'cancelled'],
    ];
    private const SELLER = [
        'submitted' => ['offer' => 'offered', 'decline' => 'declined'],
        'countered' => ['offer' => 'offered', 'decline' => 'declined'],
        'expired' => ['offer' => 'offered', 'decline' => 'declined'],
    ];

    public static function all(): array
    {
        return ['submitted', 'offered', 'countered', 'accepted', 'ordered', 'declined', 'cancelled', 'expired'];
    }

    public static function label(string $status): Phrase
    {
        return match ($status) {
            'submitted' => __('Submitted'),
            'offered' => __('Offer received'),
            'countered' => __('Changes requested'),
            'accepted' => __('Accepted'),
            'ordered' => __('Ordered'),
            'declined' => __('Declined'),
            'cancelled' => __('Cancelled'),
            'expired' => __('Expired'),
            default => __('Unknown'),
        };
    }

    public static function actionLabel(string $action): Phrase
    {
        return match ($action) {
            'submit' => __('Request submitted'),
            'offer' => __('Offer sent'),
            'counter' => __('Changes requested'),
            'accept' => __('Offer accepted'),
            'order' => __('Order placed'),
            'decline' => __('Declined'),
            'cancel' => __('Request cancelled'),
            default => __('Unknown'),
        };
    }

    public static function buyerActions(string $status): array
    {
        return array_keys(self::BUYER[$status] ?? []);
    }

    public static function sellerActions(string $status): array
    {
        return array_keys(self::SELLER[$status] ?? []);
    }

    public static function effective(string $status, ?string $expiry, string $now): string
    {
        return $status === 'offered' && ($expiry === null || $expiry <= $now) ? 'expired' : $status;
    }

    public static function next(string $status, string $actor, string $action): string
    {
        $transitions = match ($actor) {
            'buyer' => self::BUYER,
            'seller' => self::SELLER,
            default => [],
        };
        return $transitions[$status][$action]
            ?? throw new LocalizedException(__('This action is no longer available. Refresh the quote request.'));
    }
}
