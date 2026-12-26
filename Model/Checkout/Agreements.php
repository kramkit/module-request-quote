<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Checkout;

use Magento\CheckoutAgreements\Api\CheckoutAgreementsListInterface;
use Magento\CheckoutAgreements\Model\AgreementModeOptions;
use Magento\CheckoutAgreements\Model\AgreementsProvider;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;

class Agreements
{
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly SearchCriteriaBuilder $criteriaBuilder,
        private readonly CheckoutAgreementsListInterface $agreementList
    ) {
    }

    /**
     * @return array<int, array{label: string, content: string, required: bool}>
     */
    public function getForStore(int $storeId): array
    {
        if (!$this->scopeConfig->isSetFlag(AgreementsProvider::PATH_ENABLED, ScopeInterface::SCOPE_STORE, $storeId)) {
            return [];
        }

        $criteria = $this->criteriaBuilder->addFilter('store_id', $storeId)->addFilter('is_active', 1)->create();
        $agreements = [];
        foreach ($this->agreementList->getList($criteria) as $agreement) {
            $isHtml = (bool)$agreement->getIsHtml();
            $agreements[(int)$agreement->getAgreementId()] = [
                'label' => $this->plainText((string)$agreement->getCheckboxText(), $isHtml),
                'content' => $this->plainText((string)$agreement->getContent(), $isHtml),
                'required' => (int)$agreement->getMode() === AgreementModeOptions::MODE_MANUAL,
            ];
        }
        ksort($agreements);
        return $agreements;
    }

    public function validate(array $agreements, array $selected): void
    {
        $accepted = [];
        foreach ($selected as $value) {
            if (!(is_int($value) || (is_string($value) && (string)(int)$value === $value))
                || (int)$value < 1 || !isset($agreements[(int)$value])
            ) {
                throw new LocalizedException(__('Review the current terms and conditions before placing the order.'));
            }
            $accepted[(int)$value] = true;
        }

        foreach ($agreements as $id => $agreement) {
            if ($agreement['required'] && !isset($accepted[$id])) {
                throw new LocalizedException(__('Please accept the required terms and conditions.'));
            }
        }
    }

    private function plainText(string $text, bool $isHtml): string
    {
        if ($isHtml) {
            $text = preg_replace('~<br\s*/?>|</(?:p|div|li|h[1-6])\s*>~i', "\n", $text) ?? $text;
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return trim($text);
    }
}
