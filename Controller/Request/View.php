<?php

declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Request;

use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\CounterDraft;
use KramKit\RequestQuote\Model\Query;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\NotFoundException;

class View extends Account implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        Config $config,
        Session $customerSession,
        private readonly Query $query,
        private readonly \KramKit\RequestQuote\Model\Payment\Hosted $hosted,
        private readonly CounterDraft $draft
    ) {
        parent::__construct($context, $config, $customerSession);
    }

    public function execute(): ResultInterface|ResponseInterface
    {
        if (!$this->authenticate()) {
            return $this->context->getResponse();
        }

        $id = $this->positiveInt($this->context->getRequest()->getParam('id'));
        if ($id === null) {
            throw new NotFoundException(__('Quote request not found.'));
        }
        try {
            $request = $this->query->getForBuyer($id);
        } catch (NoSuchEntityException $exception) {
            throw new NotFoundException(__('Quote request not found.'), $exception);
        } catch (LocalizedException $exception) {
            $this->context->getMessageManager()->addErrorMessage($exception->getMessage());
            return $this->redirect('requestquote/request/index');
        }

        $state = $request['order_id'] ? $this->hosted->buyerState($id) : null;
        $step = $this->context->getRequest()->getParam('rfq_return');
        $waiting = in_array($state, ['pending', 'open', 'checking'], true)
            && in_array($step, ['1', '2', '3'], true);
        $page = $this->page(__('Quote Request #%1', $id), [
            'quote_request' => $request,
            'counter_draft' => $this->draft->take($request),
            'payment_state' => $state,
            'payment_return_pending' => $waiting,
        ]);

        // The browser can arrive before the webhook commits. Only reread the local, buyer-scoped state.
        if ($waiting && $step !== '3') {
            $next = $this->context->getUrl()->getUrl('requestquote/request/view', [
                'id' => $id,
                '_secure' => true,
                '_nosid' => true,
                '_query' => ['rfq_return' => (int)$step + 1],
            ]);
            $page->setHeader('Refresh', ($step === '1' ? '2' : '4') . '; url=' . $next, true);
        }
        return $page;
    }
}
