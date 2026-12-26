<?php

declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Request;

use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Query;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;

class Index extends Account implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        Config $config,
        Session $customerSession,
        private readonly Query $query
    ) {
        parent::__construct($context, $config, $customerSession);
    }

    public function execute(): ResultInterface|ResponseInterface
    {
        if (!$this->authenticate()) {
            return $this->context->getResponse();
        }

        $page = $this->positiveInt($this->context->getRequest()->getParam('p')) ?? 1;
        try {
            $requests = $this->query->forBuyer($page);
        } catch (LocalizedException $exception) {
            $this->context->getMessageManager()->addErrorMessage($exception->getMessage());
            return $this->redirect('customer/account');
        }

        $pageCount = max(1, (int)ceil($requests['total'] / $requests['page_size']));
        if ($page > $pageCount) {
            return $this->redirect('requestquote/request/index', ['_query' => ['p' => $pageCount]]);
        }

        return $this->page(
            __('My Quote Requests'),
            ['requests' => $requests['rows'], 'current_page' => $page, 'page_count' => $pageCount]
        );
    }
}
