<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Block\Adminhtml\Request;

use KramKit\RequestQuote\Model\Status;
use Magento\Framework\Phrase;

class Detail extends Presentation
{
    public function getAvailableActions(): array
    {
        $request = $this->getData('quote_request');

        return $this->canManage() && $this->isReviewEnabled((int) $request['store_id'])
            ? Status::sellerActions($request['status'])
            : [];
    }

    public function getReviewUrl(): string
    {
        return $this->getUrl('kramkit_requestquote/request/review');
    }

    public function getProposalUrl(): string
    {
        return $this->getUrl('kramkit_requestquote/request/proposal');
    }

    public function getHandoffUrl(): string
    {
        return $this->getUrl('kramkit_requestquote/request/handoff');
    }

    public function getActionLabel(string $action): Phrase
    {
        return Status::actionLabel($action);
    }

    public function displayMarginAmount(?string $amount): string|Phrase
    {
        return $amount === null ? __('—') : (str_contains($amount, '.') ? rtrim(rtrim($amount, '0'), '.') : $amount);
    }

    public function displayMarginPercent(?string $percent): Phrase
    {
        return $percent === null ? __('—') : __('%1%', $this->displayMarginAmount($percent));
    }

    public function getHistory(): array
    {
        $history = $this->getData('quote_request')['history'];
        $previousPrices = [];
        $previousSubtotal = null;
        foreach ($history as $index => $event) {
            if ($event['prices'] !== []) {
                $history[$index]['previous_prices'] = $previousPrices;
                $history[$index]['previous_subtotal'] = $previousSubtotal;
                $previousPrices = $event['prices'];
                $previousSubtotal = $event['subtotal'];
            }
        }

        return $history;
    }
}
