<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Adminhtml\Report;

use KramKit\RequestQuote\Model\Reporting\Performance;
use KramKit\RequestQuote\Model\Reporting\SummaryCache;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\StoreManagerInterface;

class Index extends Action implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_RequestQuote::view';

    public function __construct(
        Context $context,
        private readonly PageFactory $pages,
        private readonly Performance $performance,
        private readonly SummaryCache $cache,
        private readonly FormKey $formKey,
        private readonly StoreManagerInterface $stores
    ) {
        parent::__construct($context);
    }

    public function execute(): Page
    {
        $days = filter_var($this->getRequest()->getParam('days'), FILTER_VALIDATE_INT);
        $days = in_array($days, Performance::WINDOWS, true) ? $days : 30;
        $refresh = false;
        if ($this->getRequest()->isPost()) {
            $key = $this->getRequest()->getPostValue('form_key');
            $refresh = is_string($key) && hash_equals($this->formKey->getFormKey(), $key);
            if (!$refresh) {
                $this->messageManager->addErrorMessage(__('Invalid Form Key. Please refresh the page.'));
            }
        }
        $page = $this->pages->create();
        $page->setActiveMenu('KramKit_RequestQuote::performance');
        $page->getConfig()->getTitle()->prepend(__('Quote Performance'));
        $names = [];
        foreach ($this->stores->getStores() as $store) {
            $names[(int)$store->getId()] = $store->getName() . ' (' . $store->getCode() . ')';
        }
        $page->getLayout()->getBlock('kramkit.requestquote.performance')->addData([
            'days' => $days,
            'windows' => Performance::WINDOWS,
            'stores' => $names,
            'report' => $this->performance->report($days, $this->cache, $refresh),
        ]);
        return $page;
    }
}
