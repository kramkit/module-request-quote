<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Reminder;

use KramKit\RequestQuote\Model\Guest\Identity;
use KramKit\RequestQuote\Model\Reminder\Preference;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Message\ManagerInterface;

class Guest implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly Identity $identity,
        private readonly Preference $preferences,
        private readonly RequestInterface $request,
        private readonly FormKey $formKey,
        private readonly RedirectFactory $redirects,
        private readonly ManagerInterface $messages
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
            $this->redirects->create()->setPath('requestquote/guest/index')->setHttpResponseCode(303),
            [__('Your session has expired. Please open the form and try again.')]
        );
    }

    public function execute()
    {
        try {
            $scope = $this->identity->scope();
        } catch (AuthorizationException $exception) {
            $this->messages->addErrorMessage($exception->getMessage());
            return $this->redirects->create()->setPath('requestquote/guest/index')->setHttpResponseCode(303);
        }
        $value = $this->request->getParam('enabled');
        if (!is_string($value) || !in_array($value, ['0', '1'], true)) {
            $this->messages->addErrorMessage(__('Choose a valid reminder preference.'));
        } else {
            $this->preferences->setGuestEnabled((int)$scope['guest_id'], (int)$scope['store_id'], $value === '1');
            $this->messages->addSuccessMessage(__('Your quote reminder preference was saved.'));
        }
        return $this->redirects->create()->setPath('requestquote/guest/index')->setHttpResponseCode(303);
    }
}
