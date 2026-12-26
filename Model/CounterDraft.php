<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model;

use Magento\Customer\Model\Session;

/** Restore a rejected storefront response once, after the controller has authorized the same offer. */
class CounterDraft
{
    private const KEY = 'kramkit_rfq_counter_draft';

    public function __construct(private readonly Session $session)
    {
    }

    public function remember(int $id, int $version, mixed $message, mixed $lines): void
    {
        $fields = [];
        if (is_array($lines) && count($lines) <= 100) {
            foreach ($lines as $itemId => $line) {
                if (is_int($itemId) && $itemId > 0 && is_array($line)) {
                    $fields[$itemId] = [
                        'unit_price' => $this->text($line['unit_price'] ?? '', 13),
                        'note' => $this->text($line['note'] ?? '', 500),
                    ];
                }
            }
        }
        $this->session->setData(self::KEY, [
            'owner' => $this->owner(),
            'id' => $id,
            'version' => $version,
            'expires' => time() + 900,
            'message' => $this->text($message, 2000),
            'lines' => $fields,
        ]);
    }

    public function take(array $request): array
    {
        $draft = $this->session->getData(self::KEY);
        if (!is_array($draft) || $draft['id'] !== (int)$request['request_id']) {
            return [];
        }
        $this->session->unsetData(self::KEY);
        if ($request['status'] !== 'offered' || $draft['version'] !== (int)$request['version']
            || $draft['expires'] <= time() || $draft['owner'] !== $this->owner()
        ) {
            return [];
        }
        return ['message' => $draft['message'], 'lines' => $draft['lines']];
    }

    private function owner(): string
    {
        return hash('sha256', $this->session->getSessionId() . ':' . (int)$this->session->getCustomerId());
    }

    private function text(mixed $value, int $limit): string
    {
        if (!is_string($value) || strlen($value) > $limit * 4 || !mb_check_encoding($value, 'UTF-8')
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)
        ) {
            return '';
        }
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        return mb_strlen($value, 'UTF-8') <= $limit ? $value : '';
    }
}
