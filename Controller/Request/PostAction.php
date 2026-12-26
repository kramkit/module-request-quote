<?php

declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Request;

use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Workflow;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;

abstract class PostAction extends Account implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        Context $context,
        Config $config,
        Session $customerSession,
        protected readonly Workflow $workflow,
        private readonly FormKey $formKey
    ) {
        parent::__construct($context, $config, $customerSession);
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        if (!$request instanceof Http || !$request->isPost()) {
            return false;
        }

        $submittedKey = $request->getPostValue('form_key');
        return is_string($submittedKey) && hash_equals($this->formKey->getFormKey(), $submittedKey);
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return new InvalidRequestException(
            $this->redirect('requestquote/request/index')->setHttpResponseCode(303),
            [__('Your session has expired. Please open the form and try again.')]
        );
    }

    protected function message(mixed $value): string
    {
        if (!is_string($value)) {
            throw new LocalizedException(__('Enter a plain-text message of up to 2,000 characters.'));
        }

        return $value;
    }
}
