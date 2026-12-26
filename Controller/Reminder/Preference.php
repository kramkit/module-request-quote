<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Reminder;

use KramKit\RequestQuote\Model\Reminder\Preference as Preferences;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

class Preference implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly Session $session,
        private readonly RequestInterface $request,
        private readonly FormKey $formKey,
        private readonly RedirectFactory $redirects,
        private readonly ManagerInterface $messages,
        private readonly StoreManagerInterface $stores,
        private readonly Preferences $preferences
    ) {
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        if (!$request instanceof Http || !$request->isPost()) {
            return false;
        }
        $key = $request->getPostValue('form_key');
        return is_string($key) && hash_equals($this->formKey->getFormKey(), $key);
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return new InvalidRequestException(
            $this->redirects->create()->setPath('requestquote/request/index')->setHttpResponseCode(303),
            [__('Your session has expired. Please open the form and try again.')]
        );
    }

    public function execute()
    {
        $redirect = $this->redirects->create();
        if (!$this->session->authenticate()) {
            return $redirect->setPath('customer/account/login')->setHttpResponseCode(303);
        }
        $value = $this->request->getParam('enabled');
        if (!is_string($value) || !in_array($value, ['0', '1'], true)) {
            $this->messages->addErrorMessage(__('Choose a valid reminder preference.'));
        } else {
            $this->preferences->setEnabled((int)$this->session->getCustomerId(), (int)$this->stores->getStore()->getId(), $value === '1');
            $this->messages->addSuccessMessage(__('Your quote reminder preference was saved.'));
        }
        return $redirect->setPath('requestquote/request/index')->setHttpResponseCode(303);
    }
}
