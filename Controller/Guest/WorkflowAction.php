<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Guest;

use KramKit\RequestQuote\Model\Guest\Identity;
use KramKit\RequestQuote\Model\Workflow;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Data\Form\FormKey;

abstract class WorkflowAction extends PostAction
{
    public function __construct(
        Context $context,
        Identity $identity,
        FormKey $formKey,
        protected readonly Workflow $workflow
    ) {
        parent::__construct($context, $identity, $formKey);
    }
}
