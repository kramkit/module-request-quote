<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Guest;

use KramKit\RequestQuote\Model\Guest\Identity;
use KramKit\RequestQuote\Model\CounterDraft;
use KramKit\RequestQuote\Model\Query;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\NotFoundException;

class View extends Portal implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        Identity $identity,
        private readonly Query $query,
        private readonly CounterDraft $draft
    ) {
        parent::__construct($context, $identity);
    }

    public function execute(): ResultInterface
    {
        if (!$this->identity->isVerified()) {
            return $this->redirect();
        }
        $id = $this->positiveInt($this->context->getRequest()->getParam('id'));
        if ($id === null) {
            throw new NotFoundException(__('Quote request not found.'));
        }

        try {
            $quote = $this->query->getForGuest($id);
        } catch (NoSuchEntityException $exception) {
            throw new NotFoundException(__('Quote request not found.'), $exception);
        }
        return $this->page(__('Guest Quote Request #%1', $id), [
            'quote_request' => $quote,
            'counter_draft' => $this->draft->take($quote),
        ]);
    }
}
