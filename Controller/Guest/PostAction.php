<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Guest;

use KramKit\RequestQuote\Model\Guest\Identity;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;

abstract class PostAction extends Portal implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(Context $context, Identity $identity, private readonly FormKey $formKey)
    {
        parent::__construct($context, $identity);
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        if (!$request instanceof Http || !$request->isPost()) {
            return false;
        }
        $provided = $request->getPostValue('form_key');
        return is_string($provided) && hash_equals($this->formKey->getFormKey(), $provided);
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return new InvalidRequestException(
            $this->redirect(),
            [__('Your session has expired. Please open the form and try again.')]
        );
    }

    protected function message(): string
    {
        $message = $this->context->getRequest()->getPostValue('message', '');
        if (!is_string($message)) {
            throw new LocalizedException(__('Enter a plain-text message of up to 2,000 characters.'));
        }
        return $message;
    }
}
