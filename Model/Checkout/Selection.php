<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Checkout;

use JsonException;
use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote\Item;

class Selection
{
    public static function capture(Item $item): array
    {
        $type = $item->getProductType();
        $product = $item->getProduct();
        if (!$product instanceof Product || $product->getTypeId() !== $type) {
            throw self::unavailable();
        }
        $virtual = (bool)$product->getIsVirtual();
        $children = array_values($item->getChildren() ?? []);
        $attributes = [];
        $child = null;
        $codes = ['info_buyRequest', 'option_ids'];
        if ($type === 'configurable') {
            $attributes = self::attributeIds(self::decode($item->getOptionByCode('attributes')?->getValue()));
            if (count($children) !== 1 || !$attributes) {
                throw self::unavailable();
            }
            $childItem = $children[0];
            $childId = self::id($childItem->getProductId());
            $child = self::child($childId, $childItem->getSku(), $childItem->getProductType());
            if (self::id($item->getOptionByCode('simple_product')?->getValue()) !== $childId
                || self::id($item->getOptionByCode('product_qty_' . $childId)?->getValue()) !== 1
                || $childItem->getHasError()
            ) {
                throw self::unavailable();
            }
            $codes = array_merge($codes, ['attributes', 'simple_product', 'product_qty_' . $childId]);
        } elseif ($children || !in_array($type, ['simple', 'virtual'], true)) {
            throw self::unavailable();
        }
        if ($virtual !== (($child['type'] ?? $type) === 'virtual')) {
            throw self::unavailable();
        }

        $options = [];
        $optionCodes = [];
        $optionIds = $item->getOptionByCode('option_ids')?->getValue();
        foreach ($optionIds === null ? [] : self::optionIds(self::optionCsv($optionIds)) as $optionId) {
            $code = 'option_' . $optionId;
            $optionCodes[] = $code;
            $optionType = $product->getOptionById($optionId)?->getType();
            $value = $item->getOptionByCode($code)?->getValue();
            $options[$optionId] = self::option($optionType, $value, true);
        }
        if (array_diff(array_keys($item->getOptionsByCode()), array_merge($codes, $optionCodes))) {
            throw self::unavailable();
        }
        if ($child !== null && array_diff(
            array_keys($childItem->getOptionsByCode()),
            array_merge(['info_buyRequest', 'parent_product_id'], $optionCodes)
        )) {
            throw self::unavailable();
        }
        ksort($options, SORT_NUMERIC);
        return ['type' => $type, 'virtual' => $virtual, 'child' => $child, 'super_attribute' => $attributes,
            'options' => $options];
    }

    public static function restore(mixed $stored, Product $product, string $description): array
    {
        $type = $product->getTypeId();
        if ($stored === null) {
            if ($description !== '' || !in_array($type, ['simple', 'virtual'], true)
                || $product->getOptions() || $product->getRequiredOptions() || $product->getHasOptions()
            ) {
                throw self::unavailable();
            }
            return ['type' => $type, 'virtual' => $type === 'virtual', 'child' => null, 'super_attribute' => [],
                'options' => []];
        }
        $data = self::decode($stored);
        if (count($data) !== 5 || !array_key_exists('child', $data) || ($data['type'] ?? null) !== $type
            || !in_array($type, ['simple', 'virtual', 'configurable'], true)
            || !is_bool($data['virtual'] ?? null) || !is_array($data['options'] ?? null)
        ) {
            throw self::unavailable();
        }
        $attributes = self::attributeIds($data['super_attribute'] ?? null);
        $child = $data['child'];
        if ($type === 'configurable') {
            if (!$attributes || !is_array($child) || count($child) !== 3) {
                throw self::unavailable();
            }
            $child = self::child($child['id'] ?? null, $child['sku'] ?? null, $child['type'] ?? null);
        } elseif ($child !== null || $attributes) {
            throw self::unavailable();
        }
        if ($data['virtual'] !== (($child['type'] ?? $type) === 'virtual')) {
            throw self::unavailable();
        }

        $options = [];
        foreach ($data['options'] as $id => $option) {
            $id = self::id($id);
            if (!is_array($option) || count($option) !== 2
                || ($option['type'] ?? null) !== $product->getOptionById($id)?->getType()
            ) {
                throw self::unavailable();
            }
            $options[$id] = self::option($option['type'] ?? null, $option['value'] ?? null);
        }
        ksort($options, SORT_NUMERIC);
        return ['type' => $type, 'virtual' => $data['virtual'], 'child' => $child, 'super_attribute' => $attributes,
            'options' => $options];
    }

    public static function buyRequest(array $selection, float $quantity): DataObject
    {
        $request = ['qty' => $quantity];
        if ($selection['super_attribute']) {
            $request['super_attribute'] = $selection['super_attribute'];
        }
        foreach ($selection['options'] as $id => $option) {
            $value = $option['value'];
            if (in_array($option['type'], ['date', 'date_time', 'time'], true)) {
                $value = [
                    'year' => (int)substr($value, 0, 4),
                    'month' => (int)substr($value, 5, 2),
                    'day' => (int)substr($value, 8, 2),
                    'hour' => (int)substr($value, 11, 2),
                    'minute' => (int)substr($value, 14, 2),
                    'date_internal' => $value,
                ];
            }
            $request['options'][$id] = $value;
        }
        return new DataObject($request);
    }

    private static function attributeIds(mixed $values): array
    {
        if (!is_array($values)) {
            throw self::unavailable();
        }
        $attributes = [];
        foreach ($values as $id => $value) {
            $attributes[self::id($id)] = self::id($value);
        }
        ksort($attributes, SORT_NUMERIC);
        return $attributes;
    }

    private static function option(mixed $type, mixed $value, bool $fromCart = false): array
    {
        switch ($type) {
            case 'field':
            case 'area':
                if (!is_string($value) || trim($value) === '' || mb_strlen($value) > 4000
                    || !mb_check_encoding($value, 'UTF-8')
                ) {
                    throw self::unavailable();
                }
                break;
            case 'drop_down':
            case 'radio':
                $value = self::id($value);
                break;
            case 'checkbox':
            case 'multiple':
                $value = self::optionIds($fromCart ? self::optionCsv($value) : $value);
                break;
            case 'date':
            case 'date_time':
            case 'time':
                if (!is_string($value) || !preg_match(
                    '/^([0-9]{4})-([0-9]{2})-([0-9]{2}) (?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$/D',
                    $value,
                    $parts
                ) || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
                    throw self::unavailable();
                }
                break;
            default:
                throw self::unavailable();
        }
        return ['type' => $type, 'value' => $value];
    }

    private static function optionCsv(mixed $value): array
    {
        if (!is_string($value) && !is_int($value)) {
            throw self::unavailable();
        }
        return explode(',', (string)$value);
    }

    private static function optionIds(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values) || !$values) {
            throw self::unavailable();
        }
        $ids = array_map(self::id(...), $values);
        if (count(array_unique($ids)) !== count($ids)) {
            throw self::unavailable();
        }
        return $ids;
    }

    private static function child(mixed $id, mixed $sku, mixed $type): array
    {
        if (!in_array($type, ['simple', 'virtual'], true) || !is_string($sku) || $sku === ''
            || mb_strlen($sku) > 255 || !mb_check_encoding($sku, 'UTF-8')
        ) {
            throw self::unavailable();
        }
        return ['id' => self::id($id), 'sku' => $sku, 'type' => $type];
    }

    private static function id(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$value)
            || (int)$value > 4294967295
        ) {
            throw self::unavailable();
        }
        return (int)$value;
    }

    private static function decode(mixed $value): array
    {
        if (!is_string($value) || strlen($value) > 65535) {
            throw self::unavailable();
        }
        try {
            $decoded = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::unavailable();
        }
        if (!is_array($decoded)) {
            throw self::unavailable();
        }
        return $decoded;
    }

    private static function unavailable(): LocalizedException
    {
        return new LocalizedException(__('An item selection cannot be used. Review its product options and request a new quote.'));
    }
}
