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
use Magento\Framework\Escaper;
use Magento\Framework\Exception\LocalizedException;

class Edit extends PostAction
{
    public function __construct(
        Context $context,
        Config $config,
        private readonly Session $buyer,
        Workflow $workflow,
        FormKey $formKey,
        private readonly Basket $basket,
        private readonly BasketInput $input,
        private readonly Escaper $escaper
    ) {
        parent::__construct($context, $config, $buyer, $workflow, $formKey);
    }

    public function execute(): ResultInterface|ResponseInterface
    {
        $post = (array)$this->context->getRequest()->getPostValue();
        $action = $post['quote_action'] ?? null;
        $productId = $action === 'product' ? $this->positiveInt($post['product'] ?? null) : null;
        if (!$this->authenticate('requestquote/request/basket')) {
            if ($productId !== null) {
                $this->buyer->setBeforeAuthUrl($this->context->getUrl()->getUrl(
                    'catalog/product/view',
                    ['id' => $productId, '_secure' => true]
                ));
            }
            $this->context->getMessageManager()->addNoticeMessage(
                __('Sign in, then use the quote list action again to add your items.')
            );
            return $this->context->getResponse();
        }

        try {
            if (!in_array($action, ['update', 'import', 'cart', 'repeat', 'product'], true)) {
                throw new LocalizedException(__('Choose a valid quote list action.'));
            }
            $revision = $this->revision($action, $post['revision'] ?? null);
            $this->basket->edit($action, $revision, $post);
        } catch (LocalizedException $exception) {
            if ($productId !== null) {
                $this->context->getMessageManager()->addErrorMessage($this->escaper->escapeHtml($exception->getMessage()));
                return $this->redirect('catalog/product/view', ['id' => $productId])->setHttpResponseCode(303);
            }
            $this->input->remember($exception->getMessage(), $post);
            return $this->redirect('requestquote/request/basket')->setHttpResponseCode(303);
        }

        $this->context->getMessageManager()->addSuccessMessage(match ($action) {
            'cart' => __('Your cart items were copied to your quote list.'),
            'repeat' => __('Items from your previous request were added to your quote list.'),
            'product' => __('The product was added to your quote list.'),
            'import' => __('SKU entries were added. Matching selections appear together on one line.'),
            default => __('Your quote list was saved.'),
        });
        return $this->redirect('requestquote/request/basket')->setHttpResponseCode(303);
    }

    private function revision(string $action, mixed $postedRevision): int
    {
        if ($postedRevision === null && in_array($action, ['cart', 'repeat', 'product'], true)) {
            return -1;
        }
        $revision = is_string($postedRevision) ? filter_var(
            $postedRevision,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0]]
        ) : false;
        if ($revision === false) {
            throw new LocalizedException(__('Open your quote list and review it before trying again.'));
        }
        return $revision;
    }
}
