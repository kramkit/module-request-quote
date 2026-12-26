<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

class PrintableOffer
{
    public function __construct(private readonly OfferCalculator $calculator)
    {
    }

    /** Build the document from the scoped request and the exact seller offer event. */
    public function build(array $request, int $version, string $storeName, string $now): array
    {
        $offer = null;
        $latestVersion = 0;
        foreach ($request['history'] as $event) {
            if ($event['action'] !== 'offer' || $event['actor_type'] !== 'seller') {
                continue;
            }
            $eventVersion = (int)$event['version'];
            $latestVersion = max($latestVersion, $eventVersion);
            if ($eventVersion === $version) {
                $offer = $event;
            }
        }
        if ($offer === null) {
            throw new NoSuchEntityException(__('Quote offer not found.'));
        }

        $amounts = $this->calculator->calculate($request['items'], $offer['prices']);
        if ($amounts['subtotal'] !== $offer['subtotal']) {
            throw new LocalizedException(__('The recorded prices could not be verified. Please contact the seller.'));
        }

        $deadlinePassed = $offer['expires_at'] === null || $offer['expires_at'] <= $now;
        $requestStatus = $request['status'];
        $status = match (true) {
            $version < $latestVersion => 'superseded',
            $requestStatus === 'ordered' => 'ordered',
            $requestStatus === 'accepted' => 'accepted',
            $requestStatus === 'expired' || ($requestStatus === 'offered' && $deadlinePassed) => 'expired',
            $requestStatus === 'offered' => 'current',
            default => 'outdated',
        };

        $items = [];
        foreach ($request['items'] as $item) {
            $items[] = [
                'name' => $item['name'],
                'sku' => $item['sku'],
                'options' => $item['options'],
                'qty' => $item['qty'],
            ] + $amounts['items'][$item['item_id']];
        }

        return [
            'request_id' => (int)$request['request_id'],
            'version' => $version,
            'store_name' => $storeName,
            'currency' => $request['currency'],
            'status' => $status,
            'request_status' => $requestStatus,
            'created_at' => $offer['created_at'],
            'expires_at' => $offer['expires_at'],
            'message' => $offer['message'],
            'items' => $items,
            'subtotal' => $amounts['subtotal'],
        ];
    }

    public static function statusPresentation(array $offer): array
    {
        return match ($offer['status']) {
            'superseded' => [__('Superseded offer'), __('A newer offer was issued for this request.')],
            'expired' => [__('Expired offer'), __('The offer deadline has passed.')],
            'ordered' => [__('Ordered'), __('An order was placed from this offer.')],
            'accepted' => [__('Accepted offer'), null],
            'outdated' => [__('Outdated offer'), __('Request status: %1', Status::label($offer['request_status']))],
            default => [__('Current offer'), null],
        };
    }
}
