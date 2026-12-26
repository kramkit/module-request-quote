<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Guest;

use Magento\Framework\Controller\Result\Redirect;

class Signout extends VerificationAction
{
    public function execute(): Redirect
    {
        $this->verification->signOut();
        $this->context->getMessageManager()->addSuccessMessage(__('You signed out of guest quote requests.'));
        return $this->redirect();
    }
}
