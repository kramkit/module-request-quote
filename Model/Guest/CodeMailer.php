<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Guest;

use Magento\Email\Model\Template;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Store\Model\ScopeInterface;

class CodeMailer
{
    public function __construct(
        private readonly TransportBuilderFactory $transportBuilders,
        private readonly ScopeConfigInterface $config
    ) {
    }

    public function send(int $storeId, string $email, #[\SensitiveParameter] string $code): bool
    {
        if ($this->config->isSetFlag(Template::XML_PATH_SYSTEM_SMTP_DISABLE, ScopeInterface::SCOPE_STORE, $storeId)) {
            return false;
        }

        try {
            $this->transportBuilders->create()
                ->setTemplateIdentifier('kramkit_rfq_guest_verify')
                ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
                ->setTemplateVars(['code' => $code])
                ->setFromByScope('general', $storeId)
                ->addTo($email)
                ->getTransport()
                ->sendMessage();
        } catch (\Throwable) {
            // A transport error may contain mail content. Return the same response as for a regular delivery.
            return false;
        }
        return true;
    }
}
