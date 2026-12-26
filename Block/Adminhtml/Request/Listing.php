<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Block\Adminhtml\Request;

use KramKit\RequestQuote\Model\Admin\Inbox;
use KramKit\RequestQuote\Model\Status;
use Magento\Framework\Phrase;

class Listing extends Presentation
{
    public function getStatuses(): array
    {
        return Status::all();
    }

    public function getViewUrl(int $requestId): string
    {
        return $this->getUrl('kramkit_requestquote/request/view', ['request_id' => $requestId]);
    }

    public function getAssignmentOptions(): array
    {
        return ['' => __('All Assignments'), 'mine' => __('Assigned to Me'), 'unassigned' => __('Unassigned')];
    }

    public function getQueueOptions(): array
    {
        return [
            '' => __('All Requests'),
            Inbox::OVERDUE => __('Overdue Sales Replies'),
            Inbox::EXPIRING => __('Offers Expiring in 48 Hours'),
            ...($this->getData('approval_queue') ? [Inbox::APPROVALS => __('Pending Margin Reviews')] : []),
            Inbox::PAYMENTS => __('Unresolved Stripe Payments'),
        ];
    }

    public function getSortOptions(): array
    {
        return [
            '' => __('Queue Priority'),
            Inbox::NEWEST => __('Request Updated (Newest First)'),
            Inbox::OLDEST => __('Request Updated (Oldest First)'),
        ];
    }

    public function getPaymentStatus(?string $status): Phrase
    {
        return match ($status) {
            'pending' => __('Pending'),
            'open' => __('Awaiting Payment'),
            'checking' => __('Checking Payment'),
            'review' => __('Needs Review'),
            'paid' => __('Paid'),
            'expired' => __('Expired'),
            null => __('—'),
            default => __('Unknown'),
        };
    }

    public function getInboxNextStep(array $row): Phrase
    {
        return match ($row['card_status']) {
            'expired' => __('Unpaid session expired. Order canceled.'),
            'review' => __('Review Stripe reconciliation'),
            'pending', 'open', 'checking' => __('Await Stripe reconciliation'),
            default => $this->getNextStep($row['status'], (int)$row['store_id'], $row['expires_at']),
        };
    }

    public function getPageUrl(int $page): string
    {
        return $this->getFilterUrl(['p' => $page]);
    }

    public function getCursorUrl(?string $cursor = null): string
    {
        return $this->getFilterUrl(['cursor' => $cursor]);
    }

    public function getQueueUrl(string $queue): string
    {
        return $this->getFilterUrl(['queue' => $queue]);
    }

    public function getClearFiltersUrl(string $queue): string
    {
        return $this->getUrl('kramkit_requestquote/request/index', ['_query' => array_filter(['queue' => $queue])]);
    }

    private function getFilterUrl(array $changes): string
    {
        $filters = array_filter($changes + ($this->getData('filters') ?? []));
        return $this->getUrl('kramkit_requestquote/request/index', ['_query' => $filters]);
    }
}
