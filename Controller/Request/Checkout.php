<?php

declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Request;

use KramKit\RequestQuote\Model\Checkout\Checkout as QuoteCheckout;
use KramKit\RequestQuote\Model\Config;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\NotFoundException;

class Checkout extends Account implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        Config $config,
        Session $customerSession,
        private readonly QuoteCheckout $checkout
    ) {
        parent::__construct($context, $config, $customerSession);
    }

    public function execute(): ResultInterface|ResponseInterface
    {
        if (!$this->authenticate()) {
            return $this->context->getResponse();
        }

        $request = $this->context->getRequest();
        $id = $this->positiveInt($request->getParam('id'));
        if ($id === null) {
            throw new NotFoundException(__('Quote request not found.'));
        }

        try {
            $version = $this->positiveInt($request->getParam('version'));
            if ($version === null) {
                throw new LocalizedException(__('Open the quote request to review its current offer.'));
            }
            $review = $this->checkout->review($id, $version, []);
        } catch (NoSuchEntityException $exception) {
            throw new NotFoundException(__('Quote request not found.'), $exception);
        } catch (LocalizedException $exception) {
            $this->context->getMessageManager()->addErrorMessage($exception->getMessage());
            return $this->redirect('requestquote/request/view', ['id' => $id]);
        } catch (\Throwable) {
            $this->context->getMessageManager()->addErrorMessage(__('Checkout is unavailable. Please try again.'));
            return $this->redirect('requestquote/request/view', ['id' => $id]);
        }

        return $this->page(__('Review Quote Request #%1', $id), ['checkout_review' => $review]);
    }
}
