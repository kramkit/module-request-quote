<?php

declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Request;

use KramKit\RequestQuote\Model\CounterDraft;
use KramKit\RequestQuote\Model\CounterLines;
use KramKit\RequestQuote\Model\Workflow;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\NotFoundException;

class Respond extends PostAction
{
    public function __construct(
        Context $context,
        \KramKit\RequestQuote\Model\Config $config,
        \Magento\Customer\Model\Session $session,
        Workflow $workflow,
        FormKey $formKey,
        private readonly CounterDraft $draft
    ) {
        parent::__construct($context, $config, $session, $workflow, $formKey);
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
        $action = $request->getPostValue('quote_action');
        try {
            if ($version === null || !in_array($action, ['counter', 'accept', 'decline', 'cancel'], true)) {
                throw new LocalizedException(__('Choose an available response and try again.'));
            }
            $this->workflow->respond(
                $id,
                $version,
                $action,
                $this->message($request->getPostValue('message', '')),
                CounterLines::fromForm($request->getPostValue('counter_lines', []))
            );
            $this->context->getMessageManager()->addSuccessMessage(
                $action === 'accept' ? __('Your acceptance was recorded.') : __('Your response was recorded.')
            );
        } catch (NoSuchEntityException $exception) {
            throw new NotFoundException(__('Quote request not found.'), $exception);
        } catch (LocalizedException $exception) {
            if ($action === 'counter' && $version !== null) {
                $this->draft->remember(
                    $id,
                    $version,
                    $request->getPostValue('message', ''),
                    $request->getPostValue('counter_lines', [])
                );
            }
            $this->context->getMessageManager()->addErrorMessage($exception->getMessage());
        }

        return $this->redirect('requestquote/request/view', ['id' => $id])->setHttpResponseCode(303);
    }
}
