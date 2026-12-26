<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Payment;

use KramKit\RequestQuote\Model\Payment\Gateway;
use KramKit\RequestQuote\Model\Payment\Hosted;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Store\Model\StoreManagerInterface;

class Webhook implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly RawFactory $results,
        private readonly StoreManagerInterface $stores,
        private readonly Gateway $gateway,
        private readonly Hosted $hosted
    ) {
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        // Stripe authenticates the raw POST with its endpoint signature in execute().
        return $request instanceof Http && $request->isPost();
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function execute(): Raw
    {
        $result = $this->results->create()->setContents('');
        $store = (int)$this->stores->getStore()->getId();
        try {
            $session = $this->gateway->event(
                (string)$this->request->getContent(),
                (string)$this->request->getHeader('Stripe-Signature'),
                $store
            );
        } catch (\Throwable) {
            return $result->setHttpResponseCode(400);
        }
        try {
            $this->hosted->notify($session, $store);
        } catch (\Throwable) {
            return $result->setHttpResponseCode(503);
        }
        return $result->setHttpResponseCode(200);
    }
}
