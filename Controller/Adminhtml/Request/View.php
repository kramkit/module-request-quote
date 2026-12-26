<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Adminhtml\Request;

use KramKit\RequestQuote\Model\Admin\Draft;
use KramKit\RequestQuote\Model\Admin\Handoff;
use KramKit\RequestQuote\Model\Admin\ProposalDraft;
use KramKit\RequestQuote\Model\Admin\ReplyTemplates;
use KramKit\RequestQuote\Model\Margin\Approval;
use KramKit\RequestQuote\Model\Margin\Guard;
use KramKit\RequestQuote\Model\Query;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;

class View extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_RequestQuote::view';

    public function __construct(
        Context $context,
        private PageFactory $pageFactory,
        private Query $query,
        private Draft $draft,
        private ProposalDraft $proposals,
        private Handoff $handoffs,
        private Guard $margin,
        private Approval $approvals,
        private ReplyTemplates $replyTemplates,
        private LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $requestId = filter_var($this->getRequest()->getParam('request_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($requestId === false) {
            $this->messageManager->addErrorMessage(__('The quote request could not be found.'));
            return $this->resultRedirectFactory->create()->setPath('kramkit_requestquote/request/index');
        }

        try {
            $quoteRequest = $this->query->getForAdmin($requestId);
            $sharedDraft = $this->proposals->load($quoteRequest);
            $handoff = $this->handoffs->load($quoteRequest);
        } catch (NoSuchEntityException $exception) {
            $this->messageManager->addErrorMessage(__('The quote request could not be found.'));
            return $this->resultRedirectFactory->create()->setPath('kramkit_requestquote/request/index');
        } catch (\Exception $exception) {
            $this->logger->error('Could not load a quote request.', ['exception' => $exception]);
            $this->messageManager->addErrorMessage(__('The quote request could not be loaded. Please try again.'));
            return $this->resultRedirectFactory->create()->setPath('kramkit_requestquote/request/index');
        }

        $reviewDraft = $this->draft->consume($quoteRequest, $sharedDraft['revision']);
        $marginPreview = null;
        $marginHistory = [];
        $approvals = [];
        $marginError = null;
        $canViewMargin = $this->margin->canView();
        if (!$canViewMargin && !empty($reviewDraft['margin_adjusted'])) {
            $reviewDraft['prices'] = $reviewDraft['before_preview'];
            unset($reviewDraft['before_preview']);
        }
        if ($canViewMargin) {
            $prices = array_replace(
                array_filter(array_column($quoteRequest['items'], 'unit_price', 'item_id'), 'is_string'),
                $sharedDraft['proposal']['prices'] ?? [],
                ($reviewDraft['action'] ?? '') === 'offer' ? ($reviewDraft['prices'] ?? []) : []
            );
            try {
                $approvals = $this->approvals->history($quoteRequest);
                $marginHistory = $this->margin->history($quoteRequest);
                $marginPreview = $this->margin->preview($quoteRequest, $prices);
            } catch (LocalizedException $exception) {
                $marginError = $exception->getMessage();
            } catch (\Exception) {
                $this->logger->error('Could not load quote margin details.');
                $marginError = __('Margin details could not be loaded. Refresh the page and try again.');
            }
        }

        $resultPage = $this->pageFactory->create();
        $resultPage->setActiveMenu('KramKit_RequestQuote::requests');
        $resultPage->getConfig()->getTitle()->prepend(__('Quote Request #%1', $requestId));
        $detail = $resultPage->getLayout()->getBlock('kramkit.requestquote.detail')
            ->setData('quote_request', $quoteRequest)
            ->setData('staff_draft', $sharedDraft['proposal'])
            ->setData('draft_revision', $sharedDraft['revision'])
            ->setData('handoff', $handoff)
            ->setData('review_draft', $reviewDraft)
            ->setData('margin_preview', $marginPreview)
            ->setData('margin_history', $marginHistory)
            ->setData('approvals', $approvals)
            ->setData('independent_approval', $canViewMargin && $this->approvals->enabled((int)$quoteRequest['store_id']))
            ->setData('margin_error', $marginError)
            ->setData('can_override_margin', $marginPreview !== null && !$marginPreview['missing_costs']
                && $this->margin->canOverride((int)$quoteRequest['store_id']));
        if (in_array('offer', $detail->getAvailableActions(), true)) {
            $detail->setData('reply_templates', $this->replyTemplates->choices((int)$quoteRequest['store_id']));
        }

        return $resultPage;
    }
}
