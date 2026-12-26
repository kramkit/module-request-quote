<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Payment;

use KramKit\RequestQuote\Controller\Request\PostAction;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Payment\Hosted;
use KramKit\RequestQuote\Model\Workflow;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\NotFoundException;

class Resume extends PostAction
{
    public function __construct(
        Context $context,
        Config $config,
        Session $customerSession,
        Workflow $workflow,
        FormKey $formKey,
        private readonly Hosted $hosted
    ) {
        parent::__construct($context, $config, $customerSession, $workflow, $formKey);
    }

    public function execute(): ResultInterface|ResponseInterface
    {
        if (!$this->authenticate('requestquote/request/index')) {
            return $this->context->getResponse();
        }
        $id = $this->positiveInt($this->context->getRequest()->getPostValue('id'));
        if (!$id) {
            throw new NotFoundException(__('Quote request not found.'));
        }
        try {
            $url = $this->hosted->redirectForBuyer($id);
            if ($url !== null && $this->context->getRequest()->getPostValue('check_only') !== '1') {
                return $this->context->getResponse()->setRedirect($url, 303);
            }
        } catch (\Throwable) {
            $this->context->getMessageManager()->addErrorMessage(
                __('We could not verify the payment. Check your order or contact the store.')
            );
        }
        return $this->redirect('requestquote/request/view', ['id' => $id])->setHttpResponseCode(303);
    }
}
