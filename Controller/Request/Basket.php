<?php

declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Request;

use KramKit\RequestQuote\Block\Buyer\BasketInput;
use KramKit\RequestQuote\Model\Basket\Basket as QuoteBasket;
use KramKit\RequestQuote\Model\Basket\Templates;
use KramKit\RequestQuote\Model\Config;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;

class Basket extends Account implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        Config $config,
        Session $customerSession,
        private readonly QuoteBasket $basket,
        private readonly BasketInput $input,
        private readonly Templates $templates
    ) {
        parent::__construct($context, $config, $customerSession);
    }

    public function execute(): ResultInterface|ResponseInterface
    {
        if (!$this->authenticate('requestquote/request/basket')) {
            return $this->context->getResponse();
        }

        try {
            $basket = $this->basket->view();
            $templates = $this->templates->listing();
        } catch (LocalizedException $exception) {
            return $this->page(__('My Quote List'), ['basket_input' => ['error' => $exception->getMessage()]]);
        }

        return $this->page(__('My Quote List'), [
            'basket' => $basket,
            'basket_input' => $this->input->consume($basket),
            'list_templates' => $templates,
            'submission_token' => bin2hex(random_bytes(16)),
        ]);
    }
}
