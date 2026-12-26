<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Guest;

use KramKit\RequestQuote\Model\Guest\Cart;
use KramKit\RequestQuote\Model\Guest\Identity;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;

class Create extends Portal implements HttpGetActionInterface
{
    public function __construct(Context $context, Identity $identity, private readonly Cart $cart)
    {
        parent::__construct($context, $identity);
    }

    public function execute(): ResultInterface
    {
        if (!$this->identity->isVerified()) {
            return $this->redirect();
        }

        try {
            $preview = $this->cart->preview();
        } catch (LocalizedException $exception) {
            return $this->page(__('Request a Guest Quote'), ['cart_error' => $exception->getMessage()]);
        }

        return $this->page(__('Request a Guest Quote'), [
            'preview' => $preview,
            'submission_token' => bin2hex(random_bytes(16)),
        ]);
    }
}
