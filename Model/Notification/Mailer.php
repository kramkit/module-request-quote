<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Notification;

use Magento\Email\Model\Template;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\MailException;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Mailer
{
    private const SALES_EMAIL = 'trans_email/ident_sales/email';
    private const BUYER_TEMPLATE = 'kramkit_requestquote_update_buyer';
    private const MERCHANT_TEMPLATE = 'kramkit_requestquote_update_merchant';

    /**
     * Create a fresh transport builder for each store-scoped delivery.
     */
    public function __construct(
        private readonly TransportBuilderFactory $transportBuilderFactory,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Check Magento's native email delivery setting for the recipient's store.
     *
     * @param int $storeId
     */
    public function isDisabled(int $storeId): bool
    {
        return $this->scopeConfig->isSetFlag(
            Template::XML_PATH_SYSTEM_SMTP_DISABLE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Notify the other party using a template that takes only the request and revision numbers.
     *
     * @param array $event
     * @throws MailException
     */
    public function send(array $event): void
    {
        $storeId = (int)$event['store_id'];
        [$template, $recipient] = match ($event['actor_type']) {
            'seller' => [empty($event['guest_id']) ? self::BUYER_TEMPLATE : 'kramkit_rfq_guest_update',
                $event['customer_email']],
            'buyer' => [self::MERCHANT_TEMPLATE, $this->scopeConfig->getValue(
                self::SALES_EMAIL,
                ScopeInterface::SCOPE_STORE,
                $storeId
            )],
            default => throw new MailException(__('A quote request notification has an invalid recipient type.')),
        };
        if (!is_string($recipient) || $recipient === '') {
            throw new MailException(__('A quote request notification recipient is missing.'));
        }

        // Magento's email transport resolves delivery configuration from the current store.
        $previousStore = $this->storeManager->getStore();
        try {
            $this->storeManager->setCurrentStore($storeId);
            $this->transportBuilderFactory->create()
                ->setTemplateIdentifier($template)
                ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
                ->setTemplateVars([
                    'request_id' => (string)(int)$event['request_id'],
                    'revision' => (string)(int)$event['version'],
                ])
                ->setFromByScope('sales', $storeId)
                ->addTo($recipient)
                ->getTransport()
                ->sendMessage();
        } finally {
            $this->storeManager->setCurrentStore($previousStore->getId());
        }
    }
}
