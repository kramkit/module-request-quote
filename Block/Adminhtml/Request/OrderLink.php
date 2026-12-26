<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Block\Adminhtml\Request;

use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;

class OrderLink extends Template
{
    public function __construct(Context $context, private readonly Requests $requests, array $data = [])
    {
        parent::__construct($context, $data);
    }

    /** A customer or store deletion may have removed the negotiation while retaining the sale. */
    public function getRequestLink(): ?array
    {
        if (!$this->_authorization->isAllowed('KramKit_RequestQuote::view')) {
            return null;
        }
        $order = $this->getParentBlock()->getOrder();
        $id = (int)$order->getData('kramkit_rfq_id');
        if (!$id) {
            return null;
        }
        $db = $this->requests->connection();
        $version = $db->fetchOne(
            $db->select()->from($this->requests->table('kramkit_rfq'), 'order_version')
                ->where('request_id = ?', $id)->where('order_id = ?', $order->getId())
        );
        if (!$version || (int)$version !== (int)$order->getData('kramkit_rfq_version')) {
            return null;
        }
        return [
            'url' => $this->getUrl('kramkit_requestquote/request/view', ['request_id' => $id]),
            'id' => $id,
            'version' => (int)$version,
        ];
    }
}
