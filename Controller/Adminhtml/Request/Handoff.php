<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Adminhtml\Request;

use KramKit\RequestQuote\Model\Admin\Handoff as SalesHandoff;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Psr\Log\LoggerInterface;

class Handoff extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_RequestQuote::manage';

    public function __construct(
        Context $context,
        private readonly Http $httpRequest,
        private readonly FormKey $formKey,
        private readonly SalesHandoff $handoff,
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
        $revision = $this->integerField('handoff_revision', 0);
        $rawOwner = $this->httpRequest->getPostValue('owner_id');
        $owner = $rawOwner === '' ? null : $this->integerField('owner_id', 1);
        $note = $this->httpRequest->getPostValue('note');

        try {
            if ($version === false || $revision === false || $owner === false) {
                throw new LocalizedException(__('The handoff data is invalid. Refresh the page and try again.'));
            }
            $this->handoff->save($id, $version, $revision, $owner, $note);
            $this->messageManager->addSuccessMessage(__('The sales handoff was saved.'));
        } catch (NoSuchEntityException) {
            $this->messageManager->addErrorMessage(__('The quote request could not be found.'));
            return $redirect->setPath('kramkit_requestquote/request/index');
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Exception) {
            $this->logger->error('Could not save a sales handoff.');
            $this->messageManager->addErrorMessage(__('The sales handoff could not be saved. Please try again.'));
        }

        return $redirect->setPath('kramkit_requestquote/request/view', ['request_id' => $id]);
    }

    private function integerField(string $name, int $minimum): int|false
    {
        return filter_var($this->httpRequest->getPostValue($name), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $minimum],
        ]);
    }
}
