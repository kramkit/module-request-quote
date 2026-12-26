<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Guest;

use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Send extends VerificationAction
{
    public function execute(): Redirect
    {
        $this->identity->storeId();
        try {
            $this->verification->send($this->context->getRequest()->getPostValue('email'));
            $this->context->getMessageManager()->addSuccessMessage(
                __('If a verification code can be sent, it will arrive shortly. Enter the latest code below.')
            );
        } catch (LocalizedException $exception) {
            $this->context->getMessageManager()->addErrorMessage($exception->getMessage());
        }
        return $this->redirect();
    }
}
