<?php

declare(strict_types=1);

namespace KramKit\RequestQuote\Block\Buyer;

use Magento\Customer\Model\Session;
use Magento\Store\Model\StoreManagerInterface;

class BasketInput
{
    public function __construct(
        private readonly Session $customerSession,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /** Keep only bounded, editable fields on the redirect after a failed submission. */
    public function remember(string $error, array $post = []): void
    {
        $lines = [];
        if (is_array($post['lines'] ?? null)) {
            foreach (array_slice($post['lines'], 0, 100, true) as $key => $line) {
                if (!is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/', $key) || !is_array($line)) {
                    continue;
                }
                $lines[$key] = array_filter([
                    'qty' => $this->text($line['qty'] ?? null, 32),
                    'target_price' => $this->text($line['target_price'] ?? null, 32),
                    'buyer_note' => $this->text($line['buyer_note'] ?? null, 500),
                    'remove' => ($line['remove'] ?? null) === '1',
                ], static fn (mixed $value): bool => $value !== null);
            }
        }

        $this->customerSession->setData($this->key(), [
            'error' => $error,
            'revision' => $this->text($post['revision'] ?? null, 20),
            'fingerprint' => $this->text($post['fingerprint'] ?? null, 64),
            'lines' => $lines,
            'message' => $this->text($post['message'] ?? null, 2000),
            'text' => $this->text($post['text'] ?? null, 50000),
            'template_name' => in_array($post['template_action'] ?? null, ['save', 'replace'], true)
                ? ($this->text($post['template_name'] ?? null, 80) ?? '')
                : null,
        ]);
    }

    /** Consume the last failure and restore edits only over the exact list that was submitted. */
    public function consume(array $basket): array
    {
        $input = $this->customerSession->getData($this->key(), true);
        if (!is_array($input)) {
            return [];
        }

        if ($input['revision'] !== (string)$basket['revision'] || $input['fingerprint'] !== $basket['fingerprint']) {
            return ['error' => $input['error'], 'text' => $input['text']];
        }

        return $input;
    }

    private function key(): string
    {
        return 'kramkit_rfq_basket_input_' . (int)$this->stores->getStore()->getId()
            . '_' . (int)$this->customerSession->getCustomerId();
    }

    private function text(mixed $value, int $length): ?string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        return mb_substr($value, 0, $length, 'UTF-8');
    }
}
