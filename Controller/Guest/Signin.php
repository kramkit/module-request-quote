<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Guest;

use KramKit\RequestQuote\Model\Guest\Identity;
use Magento\Customer\Model\Account\Redirect as AccountRedirect;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Url\EncoderInterface;

class Signin extends Portal implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        Identity $identity,
        private readonly Session $session,
        private readonly EncoderInterface $encoder,
        private readonly AccountRedirect $accountRedirect
    ) {
        parent::__construct($context, $identity);
    }

    public function execute(): Redirect
    {
        $this->identity->storeId();
        if ($this->identity->customerId() > 0) {
            return $this->redirect();
        }

        // Magento may remember an earlier protected page, even for a different buyer.
        // Only the explicit claim link replaces that destination. Verification still happens by POST.
        $portal = $this->context->getUrl()->getUrl('requestquote/guest/index', [
            '_secure' => true,
            '_nosid' => true,
        ]);
        $this->session->setBeforeAuthUrl($portal);
        $this->session->setAfterAuthUrl($portal);
        if ($this->accountRedirect->getRedirectCookie()) {
            $this->accountRedirect->clearRedirectCookie();
        }

        return $this->redirect('customer/account/login', ['referer' => $this->encoder->encode($portal)]);
    }
}
