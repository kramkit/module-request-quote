<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Admin;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;

class ReplyTemplates
{
    private const PATH = 'kramkit_requestquote/sales_reply/template_';
    private const SLOTS = [1, 2, 3];

    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    public function choices(int $storeId): array
    {
        $choices = [];
        foreach (self::SLOTS as $slot) {
            $message = $this->get($storeId, $slot);
            if ($message !== '') {
                $firstLine = explode("\n", $message, 2)[0];
                $description = mb_strimwidth($firstLine, 0, 80, '…', 'UTF-8');
                $choices[$slot] = __('Template %1: %2', $slot, $description);
            }
        }
        return $choices;
    }

    public function preview(int $storeId, string $message, mixed $templateId, mixed $append): string
    {
        $slot = is_string($templateId) ? filter_var($templateId, FILTER_VALIDATE_INT) : false;
        $template = in_array($slot, self::SLOTS, true) ? $this->get($storeId, $slot) : '';
        if ($template === '') {
            throw new LocalizedException(__('Choose an available reply template for this store view.'));
        }
        if ($message === '') {
            return $template;
        }
        if ($append !== '1') {
            throw new LocalizedException(
                __('Select Append to message to keep the existing text and add the reply template.')
            );
        }
        $result = ProposalFields::message($message . "\n\n" . $template);
        if ($result === null) {
            throw new LocalizedException(
                __('The existing message and reply template together must be 2,000 characters or fewer.')
            );
        }
        return $result;
    }

    public static function normalize(mixed $value): ?string
    {
        $plainText = is_string($value) ? ProposalFields::message(str_replace(["\r\n", "\r"], "\n", $value)) : null;
        if ($plainText === null) {
            return null;
        }
        $plainText = trim($plainText);
        return preg_match('/[^\s\p{Cf}]/u', $plainText) === 1 ? $plainText : '';
    }

    private function get(int $storeId, int $slot): string
    {
        return self::normalize($this->config->getValue(
            self::PATH . $slot,
            ScopeInterface::SCOPE_STORE,
            $storeId
        )) ?? '';
    }
}
