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

class Place extends PostAction
{
    public function __construct(
        Context $context,
        Config $config,
        Session $customerSession,
        Workflow $workflow,
        FormKey $formKey,
        private readonly QuoteCheckout $checkout,
        private readonly \KramKit\RequestQuote\Model\Payment\Hosted $hosted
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

        $version = $this->positiveInt($request->getPostValue('version'));
        $choices = [
            'billing_id' => $request->getPostValue('billing_id', ''),
            'shipping_id' => $request->getPostValue('shipping_id', ''),
            'shipping_method' => $request->getPostValue('shipping_method', ''),
            'payment_method' => $request->getPostValue('payment_method', ''),
        ];
        try {
            $token = $request->getPostValue('token');
            if ($version === null || !is_string($token) || $token === '') {
                throw new LocalizedException(__('Review the current checkout total before placing your order.'));
            }
            $orderId = $this->checkout->place(
                $id,
                $version,
                $choices,
                $token,
                $this->agreements($request->getPostValue('agreements', []))
            );
            try {
                // Resolve the persisted method even when this is a replay with different posted choices.
                $url = $this->hosted->redirectForBuyer($id);
                if ($url !== null) {
                    return $this->context->getResponse()->setRedirect($url, 303);
                }
                if ($this->hosted->buyerState($id) !== null) {
                    return $this->redirect('requestquote/request/view', ['id' => $id])->setHttpResponseCode(303);
                }
            } catch (\Throwable) {
                $this->context->getMessageManager()->addNoticeMessage(
                    __('The order was placed. Check payment status here before trying to pay again.')
                );
                return $this->redirect('requestquote/request/view', ['id' => $id])->setHttpResponseCode(303);
            }
            $this->context->getMessageManager()->addSuccessMessage(__('Your quote order was placed.'));
            return $this->redirect('sales/order/view', ['order_id' => $orderId])->setHttpResponseCode(303);
        } catch (NoSuchEntityException $exception) {
            throw new NotFoundException(__('Quote request not found.'), $exception);
        } catch (LocalizedException $exception) {
            $this->context->getMessageManager()->addErrorMessage($exception->getMessage());
        } catch (\Throwable) {
            $this->context->getMessageManager()->addErrorMessage(
                __('The order could not be confirmed. Open the quote request to check its status.')
            );
            return $this->redirect('requestquote/request/view', ['id' => $id])->setHttpResponseCode(303);
        }

        if ($version !== null) {
            try {
                $review = $this->checkout->review($id, $version, $choices);
            } catch (NoSuchEntityException $exception) {
                throw new NotFoundException(__('Quote request not found.'), $exception);
            } catch (\Throwable) {
                return $this->redirect('requestquote/request/view', ['id' => $id])->setHttpResponseCode(303);
            }
            return $this->page(__('Review Quote Request #%1', $id), ['checkout_review' => $review]);
        }

        return $this->redirect('requestquote/request/view', ['id' => $id])->setHttpResponseCode(303);
    }

    /** @return int[] */
    private function agreements(mixed $submitted): array
    {
        if (!is_array($submitted) || !array_is_list($submitted)) {
            throw new LocalizedException(__('Review the checkout agreements before placing your order.'));
        }

        $agreements = [];
        foreach ($submitted as $value) {
            $id = $this->positiveInt($value);
            if ($id === null) {
                throw new LocalizedException(__('Review the checkout agreements before placing your order.'));
            }
            $agreements[] = $id;
        }
        return $agreements;
    }
}
