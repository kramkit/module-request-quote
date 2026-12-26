<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Guest;

use KramKit\RequestQuote\Model\CounterDraft;
use KramKit\RequestQuote\Model\CounterLines;
use KramKit\RequestQuote\Model\Workflow;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\NotFoundException;

class Respond extends WorkflowAction
{
    public function __construct(
        Context $context,
        \KramKit\RequestQuote\Model\Guest\Identity $identity,
        FormKey $formKey,
        Workflow $workflow,
        private readonly CounterDraft $draft
    ) {
        parent::__construct($context, $identity, $formKey, $workflow);
    }

    public function execute(): Redirect
    {
        if (!$this->identity->isVerified()) {
            return $this->redirect();
        }

        $request = $this->context->getRequest();
        $id = $this->positiveInt($request->getPostValue('id'));
        if ($id === null) {
            throw new NotFoundException(__('Quote request not found.'));
        }
        $version = $this->positiveInt($request->getPostValue('version'));
        $action = $request->getPostValue('quote_action');
        $messages = $this->context->getMessageManager();
        try {
            if ($version === null || !in_array($action, ['counter', 'decline', 'cancel'], true)) {
                throw new LocalizedException(__('Choose an available response and try again.'));
            }
            $this->workflow->respondGuest(
                $id,
                $version,
                $action,
                $this->message(),
                CounterLines::fromForm($request->getPostValue('counter_lines', []))
            );
            $messages->addSuccessMessage(__('Your response was recorded.'));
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
            $messages->addErrorMessage($exception->getMessage());
        }

        return $this->redirect('requestquote/guest/view', ['id' => $id]);
    }
}
