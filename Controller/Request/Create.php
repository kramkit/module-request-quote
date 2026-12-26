<?php

declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Request;

use KramKit\RequestQuote\Model\CartSnapshot;
use KramKit\RequestQuote\Model\Config;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;

class Create extends Account implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        Config $config,
        Session $customerSession,
        private readonly CartSnapshot $cartSnapshot
    ) {
        parent::__construct($context, $config, $customerSession);
    }

    public function execute(): ResultInterface|ResponseInterface
    {
        if (!$this->authenticate()) {
            return $this->context->getResponse();
        }

        try {
            $preview = $this->cartSnapshot->preview();
            if (!$preview['items']) {
                throw new LocalizedException(__('Add items to your cart to request a quote.'));
            }
        } catch (LocalizedException $exception) {
            $this->context->getMessageManager()->addErrorMessage($exception->getMessage());
            return $this->redirect('checkout/cart');
        }

        return $this->page(
            __('Request a Quote'),
            ['preview' => $preview, 'submission_token' => bin2hex(random_bytes(16))]
        );
    }
}
