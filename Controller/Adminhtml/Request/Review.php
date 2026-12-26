<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Adminhtml\Request;

use KramKit\RequestQuote\Model\Admin\Draft;
use KramKit\RequestQuote\Model\Workflow;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Psr\Log\LoggerInterface;

class Review extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_RequestQuote::manage';

    public function __construct(
        Context $context,
        private Http $httpRequest,
        private FormKey $formKey,
        private Workflow $workflow,
        private Draft $draft,
        private LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed('KramKit_RequestQuote::view');
    }

    public function execute(): Redirect
    {
        $redirect = $this->resultRedirectFactory->create();
        $formKey = $this->httpRequest->getPostValue('form_key');
        if (!$this->httpRequest->isPost() || !is_string($formKey)
            || !hash_equals($this->formKey->getFormKey(), $formKey)
        ) {
            $this->messageManager->addErrorMessage(__('Invalid Form Key. Please refresh the page.'));
            return $redirect->setPath('kramkit_requestquote/request/index');
        }

        $requestId = filter_var($this->httpRequest->getPostValue('request_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($requestId === false) {
            $this->messageManager->addErrorMessage(__('The quote request could not be found.'));
            return $redirect->setPath('kramkit_requestquote/request/index');
        }

        $version = filter_var($this->httpRequest->getPostValue('version'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        $draftRevision = filter_var($this->httpRequest->getPostValue('draft_revision'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0],
        ]);
        $action = $this->httpRequest->getPostValue('review_action');
        $message = $this->httpRequest->getPostValue('message', '');
        $prices = $action === 'offer' ? $this->httpRequest->getPostValue('prices') : [];
        $rawDays = $action === 'offer' ? $this->httpRequest->getPostValue('days') : null;
        $days = $action === 'offer' ? filter_var(
            $rawDays,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 90]]
        ) : 0;

        try {
            if ($version === false || $draftRevision === false
                || !in_array($action, ['offer', 'decline', 'approve', 'reject'], true)
                || !is_string($message) || !is_array($prices)
            ) {
                throw new LocalizedException(__('The review data is invalid. Refresh the page and try again.'));
            }
            if ($days === false) {
                throw new LocalizedException(__('Enter an expiry between 1 and 90 days.'));
            }

            if ($action === 'approve' || $action === 'reject') {
                $note = $this->httpRequest->getPostValue('decision_note', '');
                if (!is_string($note) || $draftRevision < 1) {
                    throw new LocalizedException(__('The margin decision is invalid. Refresh the page and try again.'));
                }
                $this->workflow->decide($requestId, $version, $draftRevision, $action, $note);
                $this->draft->clear($requestId);
                $this->messageManager->addSuccessMessage($action === 'approve'
                    ? __('The exception was approved and the reviewed offer was published.')
                    : __('The exception was rejected. The draft is available for revision.'));
                return $redirect->setPath('kramkit_requestquote/request/view', ['request_id' => $requestId]);
            }

            $exceptionReason = $action === 'offer' && $this->httpRequest->getPostValue('publish_margin_exception') === '1'
                ? $this->httpRequest->getPostValue('margin_exception_reason') : null;
            $this->workflow->review($requestId, $version, $action, $prices, $days, $message, $draftRevision, $exceptionReason);
            $this->draft->clear($requestId);
            $this->messageManager->addSuccessMessage(
                $action === 'offer' ? __('The offer was published.') : __('The quote request was declined.')
            );
        } catch (NoSuchEntityException $exception) {
            $this->messageManager->addErrorMessage(__('The quote request could not be found.'));
            return $redirect->setPath('kramkit_requestquote/request/index');
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
            if ($version !== false && $draftRevision !== false && in_array($action, ['offer', 'decline'], true)) {
                $this->draft->save($requestId, $version, $action, $message, $prices, $rawDays, [
                    'draft_revision' => $draftRevision,
                ]);
            }
        } catch (\Exception $exception) {
            $this->logger->error('Could not review a quote request.');
            $this->messageManager->addErrorMessage(__('The review could not be saved. Please try again.'));
        }

        return $redirect->setPath('kramkit_requestquote/request/view', ['request_id' => $requestId]);
    }
}
