<?php

declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Request;

use KramKit\RequestQuote\Block\Buyer\BasketInput;
use KramKit\RequestQuote\Model\Basket\Basket;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Workflow;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;

class Send extends PostAction
{
    public function __construct(
        Context $context,
        Config $config,
        Session $customerSession,
        Workflow $workflow,
        FormKey $formKey,
        private readonly Basket $basket,
        private readonly BasketInput $input
    ) {
        parent::__construct($context, $config, $customerSession, $workflow, $formKey);
    }

    public function execute(): ResultInterface|ResponseInterface
    {
        if (!$this->authenticate('requestquote/request/basket')) {
            return $this->context->getResponse();
        }

        $post = (array)$this->context->getRequest()->getPostValue();
        try {
            $revision = $post['revision'] ?? null;
            $fingerprint = $post['fingerprint'] ?? null;
            $token = $post['submission_token'] ?? null;
            $revision = is_string($revision)
                ? filter_var($revision, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]])
                : false;

            if ($revision === false || !is_string($fingerprint) || !is_string($token)) {
                throw new LocalizedException(__('Open your quote list and review it before sending again.'));
            }
            $id = $this->basket->send($revision, $fingerprint, $token, $post);
        } catch (LocalizedException $exception) {
            $this->input->remember($exception->getMessage(), $post);
            return $this->redirect('requestquote/request/basket')->setHttpResponseCode(303);
        }

        $this->context->getMessageManager()->addSuccessMessage(__('Your quote request was submitted.'));
        return $this->redirect('requestquote/request/view', ['id' => $id])->setHttpResponseCode(303);
    }
}
