<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Request;

use KramKit\RequestQuote\Block\Buyer\BasketInput;
use KramKit\RequestQuote\Model\Basket\Templates;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Workflow;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;

class Template extends PostAction
{
    public function __construct(
        Context $context,
        Config $config,
        Session $customerSession,
        Workflow $workflow,
        FormKey $formKey,
        private readonly Templates $templates,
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
            switch ($post['template_action'] ?? null) {
                case 'save':
                    $this->save($post);
                    $success = __('Your quote list template was saved.');
                    break;
                case 'replace':
                    $reference = $post['template_ref'] ?? null;
                    if (($post['confirm_replace'] ?? null) !== '1' || !is_string($reference)
                        || !preg_match('/\A([1-9][0-9]{0,9}):([1-9][0-9]{0,9})\z/', $reference, $matches)
                    ) {
                        throw new LocalizedException(__('Choose a template and confirm that you want to replace it.'));
                    }
                    $this->save($post, [$this->number($matches[1]), $this->number($matches[2])]);
                    $success = __('Your quote list template was replaced.');
                    break;
                case 'append':
                    $this->templates->append(
                        $this->number($post['revision'] ?? null, 0),
                        $this->number($post['template_id'] ?? null),
                        $this->number($post['template_revision'] ?? null)
                    );
                    $success = __('The template items were added to your quote list.');
                    break;
                case 'delete':
                    if (($post['confirm_delete'] ?? null) !== '1') {
                        throw new LocalizedException(__('Confirm that you want to delete this template.'));
                    }
                    $this->templates->delete(
                        $this->number($post['template_id'] ?? null),
                        $this->number($post['template_revision'] ?? null)
                    );
                    $success = __('Your quote list template was deleted.');
                    break;
                default:
                    throw new LocalizedException(__('Choose a valid quote list template action.'));
            }
            $this->context->getMessageManager()->addSuccessMessage($success);
        } catch (LocalizedException $exception) {
            $this->input->remember($exception->getMessage(), $post);
        }

        return $this->redirect('requestquote/request/basket')->setHttpResponseCode(303);
    }

    /** @param array{int,int}|null $replacement */
    private function save(array $post, ?array $replacement = null): void
    {
        $fingerprint = $post['fingerprint'] ?? null;
        if (!is_string($fingerprint)) {
            throw new LocalizedException(__('Open your quote list and review it before saving a template.'));
        }
        $this->templates->save($this->number($post['revision'] ?? null, 0), $fingerprint, $post, $replacement);
    }

    private function number(mixed $value, int $minimum = 1): int
    {
        $number = is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum, 'max_range' => 4294967295]])
            : false;
        if ($number === false) {
            throw new LocalizedException(__('Open your quote list and review the template before trying again.'));
        }
        return $number;
    }
}
