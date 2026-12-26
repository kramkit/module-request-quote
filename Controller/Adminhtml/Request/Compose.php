<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Adminhtml\Request;

use KramKit\RequestQuote\Model\Admin\OfferComposer;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Compose extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_RequestQuote::initiate';

    public function __construct(
        Context $context,
        private readonly Http $httpRequest,
        private readonly FormKey $formKey,
        private readonly OfferComposer $composer,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $redirect = $this->resultRedirectFactory->create();
        $post = $this->httpRequest->getPostValue();
        if (!$this->httpRequest->isPost() || !is_string($post['form_key'] ?? null)
            || !hash_equals($this->formKey->getFormKey(), $post['form_key'])
        ) {
            $this->messageManager->addErrorMessage(__('Invalid Form Key. Please refresh the page.'));
            return $redirect->setPath('kramkit_requestquote/request/index');
        }

        try {
            $action = is_string($post['offer_action'] ?? null) ? $post['offer_action'] : '';
            if ($action === 'preview') {
                $this->composer->preview($post);
            } else {
                $id = $this->composer->confirm($action, $post['preview_token'] ?? null);
                if ($id !== null) {
                    $this->messageManager->addSuccessMessage(__('The offer is available in the customer account.'));
                    return $redirect->setPath('kramkit_requestquote/request/view', ['request_id' => $id]);
                }
            }
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Throwable $exception) {
            $this->logger->error('Could not process the sales offer.', ['type' => $exception::class]);
            $this->messageManager->addErrorMessage(__('Could not process this offer. Check the inbox before retrying.'));
        }
        return $redirect->setPath('kramkit_requestquote/request/create');
    }
}
