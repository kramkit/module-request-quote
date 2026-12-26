<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Adminhtml\Request;

use KramKit\RequestQuote\Model\Admin\Inbox;
use KramKit\RequestQuote\Model\Admin\SalesOffer;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_RequestQuote::view';

    public function __construct(
        Context $context,
        private PageFactory $pageFactory,
        private Inbox $inbox,
        private SalesOffer $offers,
        private LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        $request = $this->getRequest();
        $cursor = $request->getParam('cursor');
        $pageNumber = filter_var($request->getParam('p'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 2147483647],
        ]);

        $resultPage = $this->pageFactory->create();
        $resultPage->setActiveMenu('KramKit_RequestQuote::requests');
        $resultPage->getConfig()->getTitle()->prepend(__('Quote Requests'));

        $listing = $resultPage->getLayout()->getBlock('kramkit.requestquote.listing');
        try {
            $stores = $this->inbox->storeNames();
            $filters = $this->inbox->normalizeFilters($request->getParams(), $stores);
            $listing->setData('filters', $filters);
            $listing->setData('approval_queue', $this->inbox->hasApprovalQueue($stores));
            $listing->setData('stores', $stores);
            $listing->setData('results', $pageNumber !== false && $cursor === null
                ? $this->inbox->page($pageNumber, $filters)
                : $this->inbox->browse($filters, $cursor));
            $listing->setData('can_initiate', (bool)$this->offers->storeOptions());
        } catch (\Exception $exception) {
            $this->logger->error('Could not load the quote request inbox.', ['exception' => $exception]);
            $this->messageManager->addErrorMessage(__('The quote requests could not be loaded. Please try again.'));
        }

        return $resultPage;
    }
}
