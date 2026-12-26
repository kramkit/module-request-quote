<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Adminhtml\Request;

use KramKit\RequestQuote\Model\Admin\Draft;
use KramKit\RequestQuote\Model\Admin\ProposalDraft;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Psr\Log\LoggerInterface;

class Proposal extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_RequestQuote::manage';

    public function __construct(
        Context $context,
        private readonly Http $httpRequest,
        private readonly FormKey $formKey,
        private readonly ProposalDraft $proposals,
        private readonly Draft $draft,
        private readonly LoggerInterface $logger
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

        $id = $this->integerField('request_id', 1);
        if ($id === false) {
            $this->messageManager->addErrorMessage(__('The quote request could not be found.'));
            return $redirect->setPath('kramkit_requestquote/request/index');
        }

        $version = $this->integerField('version', 1);
        $revision = $this->integerField('draft_revision', 0);
        $action = $this->httpRequest->getPostValue('proposal_action');
        if ($version === false || $revision === false || !in_array($action, [
            'copy_targets',
            'copy_counter_prices',
            'adjust_prices',
            'preview_margin',
            'apply_margin_floor',
            'preview_reply_template',
            'save_draft',
            'request_approval',
            'discard_draft',
        ], true)) {
            $this->messageManager->addErrorMessage(__('The proposal data is invalid. Refresh the page and try again.'));
            return $redirect->setPath('kramkit_requestquote/request/view', ['request_id' => $id]);
        }

        $input = [
            'prices' => $this->httpRequest->getPostValue('prices'),
            'days' => $this->httpRequest->getPostValue('days'),
            'message' => $this->httpRequest->getPostValue('message', ''),
            'percent' => $this->httpRequest->getPostValue('percent'),
            'margin_exception_reason' => $this->httpRequest->getPostValue('margin_exception_reason'),
            'reply_template' => $this->httpRequest->getPostValue('reply_template'),
            'append_reply_template' => $this->httpRequest->getPostValue('append_reply_template'),
        ];
        try {
            $fields = $this->proposals->apply($id, $version, $revision, $action, $input);
            if ($fields !== []) {
                $this->recoverForm($id, $version, $revision, $fields + $input);
                if ($action === 'preview_reply_template') {
                    $this->messageManager->addSuccessMessage(__('Review the reply template in Message to Customer.'));
                }
            } else {
                $this->draft->clear($id);
                $this->messageManager->addSuccessMessage(match ($action) {
                    'request_approval' => __('The proposal was saved for independent review. No offer was sent.'),
                    'save_draft' => __('The staff draft was saved.'),
                    default => __('The staff draft was discarded.'),
                });
            }
        } catch (NoSuchEntityException) {
            $this->messageManager->addErrorMessage(__('The quote request could not be found.'));
            return $redirect->setPath('kramkit_requestquote/request/index');
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
            if ($action !== 'discard_draft') {
                $this->recoverForm($id, $version, $revision, $input);
            }
        } catch (\Exception) {
            $this->logger->error('Could not prepare a quote proposal.');
            $this->messageManager->addErrorMessage(__('The proposal action could not be completed. Please try again.'));
        }

        return $redirect->setPath('kramkit_requestquote/request/view', ['request_id' => $id]);
    }

    private function integerField(string $name, int $minimum): int|false
    {
        return filter_var($this->httpRequest->getPostValue($name), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $minimum],
        ]);
    }

    private function recoverForm(int $id, int $version, int $revision, array $fields): void
    {
        $this->draft->save($id, $version, 'offer', $fields['message'], $fields['prices'], $fields['days'], [
            'draft_revision' => $revision,
            'percent' => $fields['percent'],
            'before_preview' => $fields['before_preview'] ?? null,
            'margin_adjusted' => $fields['margin_adjusted'] ?? false,
        ]);
    }
}
