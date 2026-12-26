<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Request;

use KramKit\RequestQuote\Model\Basket\Templates;
use KramKit\RequestQuote\Model\Config;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\NotFoundException;

class TemplateView extends Account implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        Config $config,
        Session $customerSession,
        private readonly Templates $templates
    ) {
        parent::__construct($context, $config, $customerSession);
    }

    public function execute(): ResultInterface|ResponseInterface
    {
        if (!$this->authenticate('requestquote/request/basket')) {
            return $this->context->getResponse();
        }

        $id = $this->positiveInt($this->context->getRequest()->getParam('id'));
        if ($id === null || $id > 4294967295) {
            throw new NotFoundException(__('Quote list template not found.'));
        }
        try {
            $preview = $this->templates->preview($id);
        } catch (NoSuchEntityException $exception) {
            throw new NotFoundException(__('Quote list template not found.'), $exception);
        }

        return $this->page(__('Review Quote List Template'), $preview);
    }
}
