<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Request;

use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\OfferComparison;
use KramKit\RequestQuote\Model\Query;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Response\HttpInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\NotFoundException;
use Magento\Store\Model\StoreManagerInterface;

class Compare extends Account implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        Config $config,
        Session $session,
        private readonly Query $query,
        private readonly OfferComparison $comparison,
        private readonly StoreManagerInterface $stores
    ) {
        parent::__construct($context, $config, $session);
    }

    public function execute(): ResultInterface|ResponseInterface
    {
        if (!$this->authenticate()) {
            $response = $this->context->getResponse();
            if ($response instanceof HttpInterface) {
                $response->setHeader('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0', true);
            }
            return $response;
        }
        $http = $this->context->getRequest();
        $id = $this->positiveInt($http->getParam('id'));
        if ($id === null) {
            throw new NotFoundException(__('Quote offer not found.'));
        }
        try {
            $request = $this->query->getForBuyer($id);
            $name = (string)$this->stores->getStore((int)$request['store_id'])->getFrontendName();
            $comparison = $this->comparison->build(
                $request,
                $http->getParam('first'),
                $http->getParam('second'),
                $name,
                gmdate('Y-m-d H:i:s')
            );
        } catch (NoSuchEntityException $exception) {
            throw new NotFoundException(__('Quote offer not found.'), $exception);
        } catch (LocalizedException) {
            $this->context->getMessageManager()->addErrorMessage(
                __('The offers could not be verified. Please review your quote request.')
            );
            return $this->redirect('requestquote/request/view', ['id' => $id, '_secure' => true, '_nosid' => true])
                ->setHeader('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0', true);
        }
        return $this->page(__('Compare Offers for Request #%1', $id), [
            'comparison' => $comparison,
            'request_id' => $id,
        ])
            ->setHeader('Referrer-Policy', 'same-origin', true)
            ->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
    }
}
