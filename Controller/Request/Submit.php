<?php

declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Request;

use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;

class Submit extends PostAction
{
    public function execute(): ResultInterface|ResponseInterface
    {
        if (!$this->authenticate('requestquote/request/create')) {
            return $this->context->getResponse();
        }

        $request = $this->context->getRequest();
        try {
            $fingerprint = $request->getPostValue('fingerprint');
            $token = $request->getPostValue('submission_token');
            if (!is_string($fingerprint) || !is_string($token)) {
                throw new LocalizedException(__('Review your cart items and submit a new request.'));
            }
            $id = $this->workflow->submit($fingerprint, $token, $this->message($request->getPostValue('message', '')));
        } catch (LocalizedException $exception) {
            $this->context->getMessageManager()->addErrorMessage($exception->getMessage());
            return $this->redirect('requestquote/request/create')->setHttpResponseCode(303);
        }

        $this->context->getMessageManager()->addSuccessMessage(__('Your quote request was submitted.'));
        return $this->redirect('requestquote/request/view', ['id' => $id])->setHttpResponseCode(303);
    }
}
