<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Block\Adminhtml\Request;

use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Status;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Phrase;

abstract class Presentation extends Template
{
    public function __construct(Context $context, private Config $config, array $data = [])
    {
        parent::__construct($context, $data);
    }

    public function getStatusLabel(string $status): Phrase
    {
        return $status === 'offered' ? __('Offer sent') : Status::label($status);
    }

    public function getNextStep(string $status, int $storeId, ?string $expiresAt): Phrase
    {
        if (Status::sellerActions($status)) {
            if (!$this->isReviewEnabled($storeId)) {
                return __('Review disabled for this store view');
            }
            return $this->canManage() ? __('Review and offer or decline') : __('Needs seller review');
        }

        if ($status === 'accepted' && $this->config->checkoutEnabled($storeId)
            && $expiresAt <= gmdate('Y-m-d H:i:s')
        ) {
            return __('Order deadline passed. Follow up with the customer.');
        }
        return match ($status) {
            'offered' => __('Awaiting customer response'),
            'accepted' => $this->config->checkoutEnabled($storeId)
                ? __('Awaiting customer checkout')
                : __('Follow up with the customer manually'),
            'ordered' => __('Order placed'),
            default => __('No action required'),
        };
    }

    public function getOrderUrl(?int $orderId): ?string
    {
        if ($orderId === null || $orderId < 1 || !$this->_authorization->isAllowed('Magento_Sales::actions_view')) {
            return null;
        }

        return $this->getUrl('sales/order/view', ['order_id' => $orderId]);
    }

    public function displayAmount(?string $amount): string|Phrase
    {
        return $amount ?? __('—');
    }

    public function getInboxUrl(): string
    {
        return $this->getUrl('kramkit_requestquote/request/index');
    }

    public function isReviewEnabled(int $storeId): bool
    {
        return $this->config->isEnabled($storeId);
    }

    protected function canManage(): bool
    {
        return $this->_authorization->isAllowed('KramKit_RequestQuote::view')
            && $this->_authorization->isAllowed('KramKit_RequestQuote::manage');
    }
}
