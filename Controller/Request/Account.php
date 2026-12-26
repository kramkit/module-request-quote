<?php

declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Request;

use KramKit\RequestQuote\Block\Buyer\QuotePage;
use KramKit\RequestQuote\Model\Config;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\NotFoundException;
use Magento\Framework\Phrase;
use Magento\Framework\View\Result\Page;

abstract class Account implements ActionInterface
{
    public function __construct(
        protected readonly Context $context,
        private readonly Config $config,
        private readonly Session $customerSession
    ) {
    }

    protected function authenticate(?string $loginReturnPath = null): bool
    {
        if (!$this->config->isEnabled()) {
            throw new NotFoundException(__('Page not found.'));
        }

        if ($this->customerSession->authenticate()) {
            return true;
        }

        if ($loginReturnPath !== null) {
            $this->customerSession->setBeforeAuthUrl($this->context->getUrl()->getUrl($loginReturnPath));
        }

        return false;
    }

    protected function positiveInt(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $number === false ? null : $number;
    }

    protected function page(Phrase $title, array $data): Page
    {
        /** @var Page $result */
        $result = $this->context->getResultFactory()->create(ResultFactory::TYPE_PAGE);
        $result->getConfig()->getTitle()->set($title);
        $result->setHeader('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0', true);
        $block = $result->getLayout()->getBlock('kramkit.requestquote.page');
        if (!$block instanceof QuotePage) {
            throw new NotFoundException(__('Page not found.'));
        }
        $block->addData($data);
        return $result;
    }

    protected function redirect(string $path, array $params = []): Redirect
    {
        return $this->context->getResultRedirectFactory()->create()->setPath($path, $params);
    }
}
