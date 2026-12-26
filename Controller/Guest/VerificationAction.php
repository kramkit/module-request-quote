<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Guest;

use KramKit\RequestQuote\Model\Guest\Identity;
use KramKit\RequestQuote\Model\Guest\Verification;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Data\Form\FormKey;

abstract class VerificationAction extends PostAction
{
    public function __construct(
        Context $context,
        Identity $identity,
        FormKey $formKey,
        protected readonly Verification $verification
    ) {
        parent::__construct($context, $identity, $formKey);
    }
}
