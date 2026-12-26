<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Guest;

use KramKit\RequestQuote\Model\Guest\Identity;
use KramKit\RequestQuote\Model\Query;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultInterface;

class Index extends Portal implements HttpGetActionInterface
{
    public function __construct(Context $context, Identity $identity, private readonly Query $query)
    {
        parent::__construct($context, $identity);
    }

    public function execute(): ResultInterface
    {
        if (!$this->identity->isVerified()) {
            return $this->page(__('Guest Quote Requests'), [
                'claim' => $this->identity->customerId() > 0,
                'challenge' => $this->identity->pending(),
            ]);
        }

        $page = $this->positiveInt($this->context->getRequest()->getParam('p')) ?? 1;
        $requests = $this->query->forGuest($page);
        $pageCount = max(1, (int)ceil($requests['total'] / $requests['page_size']));
        if ($page > $pageCount) {
            return $this->redirect('requestquote/guest/index', ['_query' => ['p' => $pageCount]]);
        }
        return $this->page(__('Guest Quote Requests'), [
            'verified' => true,
            'requests' => $requests['rows'],
            'current_page' => $page,
            'page_count' => $pageCount,
        ]);
    }
}
