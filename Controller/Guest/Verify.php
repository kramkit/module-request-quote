<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Guest;

use Magento\Framework\Controller\Result\Redirect;

class Verify extends VerificationAction
{
    public function execute(): Redirect
    {
        $request = $this->context->getRequest();
        $messages = $this->context->getMessageManager();
        $result = $this->verification->confirm($request->getPostValue('code'), $request->getPostValue('challenge'));
        if ($result === null) {
            $messages->addErrorMessage(__('The code could not be verified. Check it or request a new code.'));
            return $this->redirect();
        }

        if ($this->identity->customerId() === 0) {
            $messages->addSuccessMessage(__('Your email is verified for guest quote requests.'));
            return $this->redirect();
        }

        if ($result === 0) {
            $messages->addNoticeMessage(__('There are no guest quote requests to claim for this email in this store.'));
            return $this->redirect();
        }

        $messages->addSuccessMessage(__('Guest quote requests were added to your account.'));
        return $this->redirect('requestquote/request/index');
    }
}
