<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Adminhtml\Request;

use KramKit\RequestQuote\Model\Admin\OfferComposer;
use KramKit\RequestQuote\Model\Admin\SalesOffer;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\View\Result\PageFactory;

class Create extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_RequestQuote::initiate';

    public function __construct(
        Context $context,
        private readonly PageFactory $pages,
        private readonly SalesOffer $offers,
        private readonly OfferComposer $composer
    ) {
        parent::__construct($context);
    }

    public function execute(): Page|Redirect
    {
        $stores = $this->offers->storeOptions();
        if (!$stores) {
            $this->messageManager->addErrorMessage(__('Sales offers are unavailable for your role or store views.'));
            return $this->resultRedirectFactory->create()->setPath('kramkit_requestquote/request/index');
        }
        $state = $this->composer->current();
        if ($state && !isset($stores[(int)$state['fields']['store_id']])) {
            $state = [];
        }
        $page = $this->pages->create();
        $page->setActiveMenu('KramKit_RequestQuote::requests');
        $page->getConfig()->getTitle()->prepend(isset($state['preview']) ? __('Review Offer') : __('Create Offer'));
        $page->getLayout()->getBlock('kramkit.requestquote.create')
            ->setData('stores', $stores)->setData('state', $state);
        $this->getResponse()->setNoCacheHeaders();
        return $page;
    }
}
