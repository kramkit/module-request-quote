<?php

declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Request;

use KramKit\RequestQuote\Model\Checkout\Checkout as QuoteCheckout;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Workflow;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\NotFoundException;

class Recalculate extends PostAction
{
    public function __construct(
        Context $context,
        Config $config,
        Session $customerSession,
        Workflow $workflow,
        FormKey $formKey,
        private readonly QuoteCheckout $checkout
    ) {
        parent::__construct($context, $config, $customerSession, $workflow, $formKey);
    }

    public function execute(): ResultInterface|ResponseInterface
    {
        if (!$this->authenticate('requestquote/request/index')) {
            return $this->context->getResponse();
        }

        $request = $this->context->getRequest();
        $id = $this->positiveInt($request->getPostValue('id'));
        if ($id === null) {
            throw new NotFoundException(__('Quote request not found.'));
        }

        try {
            $version = $this->positiveInt($request->getPostValue('version'));
            if ($version === null) {
                throw new LocalizedException(__('Open the quote request to review its current offer.'));
            }
            $review = $this->checkout->review($id, $version, [
                'billing_id' => $request->getPostValue('billing_id', ''),
                'shipping_id' => $request->getPostValue('shipping_id', ''),
                'shipping_method' => $request->getPostValue('shipping_method', ''),
                'payment_method' => $request->getPostValue('payment_method', ''),
            ]);
        } catch (NoSuchEntityException $exception) {
            throw new NotFoundException(__('Quote request not found.'), $exception);
        } catch (LocalizedException $exception) {
            $this->context->getMessageManager()->addErrorMessage($exception->getMessage());
        } catch (\Throwable) {
            $this->context->getMessageManager()->addErrorMessage(__('Checkout is unavailable. Please try again.'));
        }

        return isset($review)
            ? $this->page(__('Review Quote Request #%1', $id), ['checkout_review' => $review])
            : $this->redirect('requestquote/request/view', ['id' => $id])->setHttpResponseCode(303);
    }
}
