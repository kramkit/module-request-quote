<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Reminder;

use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\MailException;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Mailer
{
    public function __construct(
        private readonly TransportBuilderFactory $builders,
        private readonly ScopeConfigInterface $config,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function send(array $row, string $kind): void
    {
        $storeId = (int)$row['store_id'];
        $recipient = $kind === 'buyer' ? $row['buyer_email'] : $this->config->getValue('trans_email/ident_sales/email', ScopeInterface::SCOPE_STORE, $storeId);
        if (!is_string($recipient) || $recipient === '') {
            throw new MailException(__('The quote reminder recipient is missing.'));
        }
        $previous = $this->stores->getStore();
        try {
            $this->stores->setCurrentStore($storeId);
            $this->builders->create()
                ->setTemplateIdentifier($kind === 'buyer' ? 'kramkit_rfq_reminder_buyer' : 'kramkit_rfq_reminder_sales')
                ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
                ->setTemplateVars(['request_id' => (string)(int)$row['request_id'], 'revision' => (string)(int)$row['version'], 'guest' => !empty($row['guest_id'])])
                ->setFromByScope('sales', $storeId)->addTo($recipient)->getTransport()->sendMessage();
        } finally {
            $this->stores->setCurrentStore($previous->getId());
        }
    }
}
