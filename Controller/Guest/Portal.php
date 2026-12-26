<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Guest;

use KramKit\RequestQuote\Block\Guest\Portal as PortalBlock;
use KramKit\RequestQuote\Model\Guest\Identity;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\NotFoundException;
use Magento\Framework\Phrase;
use Magento\Framework\View\Result\Page;

abstract class Portal implements ActionInterface
{
    public function __construct(
        protected readonly Context $context,
        protected readonly Identity $identity
    ) {
    }

    protected function page(Phrase $title, array $data): Page
    {
        /** @var Page $result */
        $result = $this->context->getResultFactory()->create(ResultFactory::TYPE_PAGE);
        $result->getConfig()->getTitle()->set($title);
        $result->setHeader('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0', true);
        $result->setHeader('Referrer-Policy', 'same-origin', true);
        $block = $result->getLayout()->getBlock('kramkit.requestquote.guest');
        if (!$block instanceof PortalBlock) {
            throw new NotFoundException(__('Page not found.'));
        }
        $block->addData($data);
        return $result;
    }

    protected function redirect(string $path = 'requestquote/guest/index', array $params = []): Redirect
    {
        $result = $this->context->getResultRedirectFactory()->create();
        return $result->setPath($path, ['_secure' => true, '_nosid' => true] + $params)
            ->setHeader('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0', true)
            ->setHttpResponseCode($this->context->getRequest()->isPost() ? 303 : 302);
    }

    protected function positiveInt(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $number === false ? null : $number;
    }
}
