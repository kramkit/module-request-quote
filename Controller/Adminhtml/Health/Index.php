<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Adminhtml\Health;

use KramKit\RequestQuote\Model\Admin\Health;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\StoreManagerInterface;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_RequestQuote::config';

    public function __construct(
        Context $context,
        private readonly PageFactory $pages,
        private readonly StoreManagerInterface $stores,
        private readonly Health $health
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed('KramKit_RequestQuote::view');
    }

    public function execute(): Page
    {
        $storeId = filter_var($this->getRequest()->getParam('store_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        $stores = $this->stores->getStores();
        $store = ($stores[$storeId] ?? $this->stores->getDefaultStoreView() ?? reset($stores)) ?: null;
        $page = $this->pages->create();
        $page->setActiveMenu('KramKit_RequestQuote::health');
        $page->getConfig()->getTitle()->prepend(__('Quote Health'));
        $page->getLayout()->getBlock('kramkit.requestquote.health')->addData([
            'stores' => $stores,
            'store' => $store,
            'features' => $store ? $this->health->features($store) : [],
            'cron' => $this->health->cron(),
        ]);
        return $page;
    }
}
