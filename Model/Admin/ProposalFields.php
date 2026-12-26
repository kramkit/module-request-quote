<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Admin;

class ProposalFields
{
    public static function message(mixed $message): ?string
    {
        if (!is_string($message) || strlen($message) > 8000 || !mb_check_encoding($message, 'UTF-8')
            || mb_strlen($message, 'UTF-8') > 2000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $message)
        ) {
            return null;
        }
        return $message;
    }

    public static function days(mixed $days): ?string
    {
        return is_string($days) && preg_match('/^[0-9]{0,3}$/D', $days) ? $days : null;
    }

    public static function prices(array $items, mixed $prices): array
    {
        $fields = [];
        if (is_array($prices) && count($prices) <= 100) {
            foreach ($items as $item) {
                $itemId = $item['item_id'];
                $price = $prices[$itemId] ?? null;
                if (is_string($price) && strlen($price) <= 32 && preg_match('/^[0-9.eE+ ,\-]*$/D', $price)) {
                    $fields[$itemId] = $price;
                }
            }
        }
        return $fields;
    }
}
