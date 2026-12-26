<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Basket;

use Magento\Framework\Exception\LocalizedException;

/** Only the quantity, target and note are editable. Product selections always come from the server. */
class Items
{
    public function append(array $saved, array $incoming): array
    {
        $items = array_column($saved, null, 'key');
        foreach ($incoming as $line) {
            $selection = $line['selection'] ?? null;
            $key = hash('sha256', json_encode([
                (int)$line['product_id'], $line['sku'], $selection, $selection === null ? $line['options'] : '',
            ], JSON_THROW_ON_ERROR));
            $candidate = [
                'key' => $key,
                'product_id' => (int)$line['product_id'],
                'sku' => $line['sku'],
                'name' => $line['name'],
                'options' => $line['options'],
                'selection' => $selection,
            ] + $this->values($line);
            if (isset($items[$key])) {
                $existing = $items[$key];
                foreach (['target_price', 'buyer_note'] as $field) {
                    if ($candidate[$field] === null || $candidate[$field] === '') {
                        $candidate[$field] = $existing[$field];
                    } elseif ($existing[$field] !== null && $existing[$field] !== ''
                        && $existing[$field] !== $candidate[$field]
                    ) {
                        throw new LocalizedException(
                            __('Conflicting targets or notes for %1. Update the existing line first.', $line['sku'])
                        );
                    }
                }
                $candidate['qty'] = $this->decimal(bcadd($existing['qty'], $candidate['qty'], 4));
            }
            $items[$key] = $candidate;
        }
        if (count($items) > 100) {
            throw new LocalizedException(__('A quote list can contain up to 100 distinct lines.'));
        }
        return array_values($items);
    }

    public function changes(mixed $lines): array
    {
        if (!is_array($lines) || !$lines || count($lines) > 100) {
            throw new LocalizedException(__('Review the current quote list and try again.'));
        }
        $changes = [];
        foreach ($lines as $key => $line) {
            if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key) || !is_array($line)
                || !in_array($line['remove'] ?? '0', ['0', '1'], true)
            ) {
                throw new LocalizedException(__('Review the current quote list and try again.'));
            }
            $changes[$key] = ($line['remove'] ?? '0') === '1' ? null : $this->values($line);
        }
        ksort($changes, SORT_STRING);
        return $changes;
    }

    public function apply(array $saved, array $changes): array
    {
        if (count($saved) !== count($changes)) {
            throw new LocalizedException(__('Your quote list changed. Reload it and review every line.'));
        }
        $items = [];
        foreach ($saved as $line) {
            $key = $line['key'];
            if (!array_key_exists($key, $changes)) {
                throw new LocalizedException(__('Your quote list changed. Reload it and review every line.'));
            }
            if ($changes[$key] !== null) {
                $items[] = $changes[$key] + $line;
            }
        }
        return $items;
    }

    public function message(mixed $value): string
    {
        return $this->plain($value, 2000);
    }

    private function values(array $line): array
    {
        $target = $line['target_price'] ?? '';
        return [
            'qty' => $this->decimal($line['qty'] ?? null),
            'target_price' => $target === '' ? null : $this->decimal($target),
            'buyer_note' => $this->plain($line['buyer_note'] ?? '', 500),
        ];
    }

    private function decimal(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D', $value)
            || bccomp($value, '0', 4) <= 0
        ) {
            throw new LocalizedException(
                __('Quantities and targets must be positive with up to eight whole digits and four decimal places.')
            );
        }
        return bcadd($value, '0', 4);
    }

    private function plain(mixed $value, int $limit): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)
        ) {
            throw new LocalizedException(__('Use plain text with up to %1 characters.', $limit));
        }
        return trim(str_replace(["\r\n", "\r"], "\n", $value));
    }
}
