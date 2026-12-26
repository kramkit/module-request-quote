<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Guest;

use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Submit extends WorkflowAction
{
    public function execute(): Redirect
    {
        if (!$this->identity->isVerified()) {
            return $this->redirect();
        }

        $request = $this->context->getRequest();
        $messages = $this->context->getMessageManager();
        try {
            $fingerprint = $request->getPostValue('fingerprint');
            $token = $request->getPostValue('submission_token');
            if (!is_string($fingerprint) || !is_string($token)) {
                throw new LocalizedException(__('Review your cart items and submit a new request.'));
            }
            $id = $this->workflow->submitGuest($fingerprint, $token, $this->message());
        } catch (LocalizedException $exception) {
            $messages->addErrorMessage($exception->getMessage());
            return $this->redirect('requestquote/guest/create');
        }

        $messages->addSuccessMessage(__('Your quote request was submitted.'));
        return $this->redirect('requestquote/guest/view', ['id' => $id]);
    }
}
