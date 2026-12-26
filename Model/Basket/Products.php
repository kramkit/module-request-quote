<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Basket;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\CartSnapshot;
use KramKit\RequestQuote\Model\Checkout\Lines;
use KramKit\RequestQuote\Model\Checkout\Selection;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Model\StoreManagerInterface;
use NumberFormatter;

class Products
{
    private const STANDALONE_TYPES = ['simple', 'virtual'];

    public function __construct(
        private readonly Access $access,
        private readonly Import $import,
        private readonly Eligibility $eligibility,
        private readonly ProductRepositoryInterface $products,
        private readonly ProductResource $productResource,
        private readonly StoreManagerInterface $stores,
        private readonly QuoteFactory $quotes,
        private readonly CartSnapshot $snapshot,
        private readonly Lines $lines,
        private readonly ResolverInterface $locale,
        private readonly CollectionFactory $collections
    ) {
    }

    public function fromProduct(int $productId, array $params): array
    {
        $scope = $this->access->buyer();
        $this->eligibility->assertAllowed([], $scope['store_id'], $scope['customer_id']);
        $product = $this->load($productId, $scope['store_id']);
        $this->eligibility->assertCategoryAllowed($product, $scope['store_id']);
        foreach (array_keys($params) as $name) {
            if (preg_match('/^options_[0-9]+_file(?:_.*)?$/D', (string)$name)) {
                throw $this->fileOption();
            }
        }
        return $this->prepare(
            $this->quote($scope),
            $product,
            $this->quantity($params['qty'] ?? '1'),
            $params['options'] ?? [],
            $params['super_attribute'] ?? []
        );
    }

    public function fromText(string $text): array
    {
        $scope = $this->access->buyer();
        $this->eligibility->assertAllowed([], $scope['store_id'], $scope['customer_id']);
        return $this->fromRows($scope, $this->import->parse($text));
    }

    /** Resolve a seller's explicit prices without recording any buyer targets. */
    public function forSale(array $scope, string $text): array
    {
        $this->access->initiator();
        $this->eligibility->assertAllowed([], $scope['store_id'], $scope['customer_id']);
        $rows = $this->import->parse($text, true);
        if (count($rows) > 1) {
            $sale = $this->standaloneSale($scope, $rows);
            if ($sale !== null) {
                return $sale;
            }
        }
        $items = $this->fromRows($scope, $rows);
        $prices = [];
        foreach ($items as $index => &$item) {
            if (isset($prices[$item['product_id']])) {
                throw new LocalizedException(__('Row %1 repeats a product. Combine its quantities.', $rows[$index]['row']));
            }
            $prices[$item['product_id']] = $item['target_price'];
            $item['target_price'] = null;
        }
        unset($item);
        $this->validateScope($scope, $items);
        return ['items' => $items, 'prices' => $prices];
    }

    /**
     * Resolve a plain SKU sheet with one fresh catalog collection and one disposable native cart.
     * Lists with options still use the full selection workflow. Never reuse this snapshot across calls.
     */
    private function standaloneSale(array $scope, array $rows): ?array
    {
        $ids = array_change_key_case(
            $this->productResource->getProductsIdsBySkus(array_column($rows, 'sku')),
            CASE_LOWER
        );
        $inputs = [];
        foreach ($rows as $row) {
            $id = (int)($ids[strtolower($row['sku'])] ?? 0);
            if (!$id) {
                throw new LocalizedException(__('Row %1 (%2). %3', $row['row'], $row['sku'], $this->unavailable()->getMessage()));
            }
            if (isset($inputs[$id])) {
                throw new LocalizedException(__('Row %1 repeats a product. Combine its quantities.', $row['row']));
            }
            $inputs[$id] = $row;
        }
        $collection = $this->collections->create();
        $collection->setStoreId($scope['store_id'])->addIdFilter(array_keys($inputs))
            ->addAttributeToSelect('*')->addWebsiteNamesToResult()->load();
        $collection->addCategoryIds()->addOptionsToResult();
        $products = $collection->getItems();
        $lines = [];
        $prices = [];
        foreach ($inputs as $id => $row) {
            $product = $products[$id] ?? null;
            if (!$product instanceof Product || strcasecmp($product->getSku(), $row['sku']) !== 0
                || !in_array($product->getTypeId(), self::STANDALONE_TYPES, true)
                || $product->getHasOptions() || $product->getRequiredOptions() || $product->getOptions()
            ) {
                return null;
            }
            $this->eligibility->assertCategoryAllowed($product, $scope['store_id']);
            $lines[] = [
                'item_id' => count($lines) + 1, 'product_id' => $id, 'sku' => $product->getSku(),
                'qty' => $row['qty'], 'options' => '', 'selection' => null, 'unit_price' => '1.0000',
            ];
            $prices[$id] = $row['target_price'];
        }
        $quote = $this->quote($scope);
        $this->lines->addStandalone($quote, $lines, $products);
        $items = [];
        foreach ($quote->getAllVisibleItems() as $line) {
            $index = (int)$line->getData('kramkit_rfq_item_id') - 1;
            $item = $this->snapshot->line($line, false);
            if (!isset($lines[$index]) || isset($items[$index]) || $lines[$index]['product_id'] !== $item['product_id']
                || $lines[$index]['qty'] !== $item['qty'] || $item['options'] !== ''
            ) {
                throw $this->unavailable();
            }
            $items[$index] = $item + ['target_price' => null, 'buyer_note' => ''];
        }
        if (count($items) !== count($lines)) {
            throw $this->unavailable();
        }
        ksort($items);
        return ['items' => $items, 'prices' => $prices];
    }

    private function fromRows(array $scope, array $rows): array
    {
        $skus = array_values(array_unique(array_column($rows, 'sku')));
        $ids = array_change_key_case($this->productResource->getProductsIdsBySkus($skus), CASE_LOWER);
        $items = [];
        $products = [];
        foreach ($rows as $row) {
            try {
                $id = (int)($ids[strtolower($row['sku'])] ?? 0);
                if (!isset($products[$id])) {
                    $product = $this->load($id, $scope['store_id']);
                    $this->eligibility->assertCategoryAllowed($product, $scope['store_id']);
                    $products[$id] = $product;
                }
                $item = $this->prepare($this->quote($scope), $products[$id], $row['qty'], [], [], true);
                $item['target_price'] = $row['target_price'];
                $items[] = $item;
            } catch (LocalizedException $e) {
                throw new LocalizedException(__('Row %1 (%2). %3', $row['row'], $row['sku'], $e->getMessage()), $e);
            }
        }
        return $items;
    }

    /** Rebuild every list line in a disposable quote to verify its selection and cumulative stock. */
    public function validate(array $items): void
    {
        if (!$items || count($items) > 100) {
            throw new LocalizedException(__('A request needs 1 to 100 valid quote list items.'));
        }
        $this->validateScope($this->access->buyer(), $items);
    }

    private function validateScope(array $scope, array $items): void
    {
        $this->eligibility->assertAllowed(array_column($items, 'product_id'), $scope['store_id'], $scope['customer_id']);
        $validated = [];
        $products = [];
        foreach (array_values($items) as $index => $item) {
            if (!is_array($item) || !is_string($item['name'] ?? null) || !is_string($item['options'] ?? null)) {
                throw $this->unavailable();
            }
            $productId = (int)($item['product_id'] ?? 0);
            $product = $products[$productId] ??= $this->load($productId, $scope['store_id']);
            $this->assertNoFileOptions($product);
            $selection = Selection::restore($item['selection'] ?? null, $product, $item['options']);
            if ($selection['child'] !== null) {
                $id = $selection['child']['id'];
                $this->assertNoFileOptions($products[$id] ??= $this->load($id, $scope['store_id']));
            }
            // Checkout reconstruction expects identifiers and positive prices on every line.
            $validated[] = ['item_id' => $index + 1, 'unit_price' => '1.0000'] + $item;
        }
        $quote = $this->quote($scope);
        $this->lines->add($quote, $validated);
        foreach ($quote->getAllVisibleItems() as $line) {
            $previous = $validated[(int)$line->getData('kramkit_rfq_item_id') - 1];
            $current = $this->snapshot->line($line, false);
            if ($current['name'] !== $previous['name'] || $current['options'] !== $previous['options']) {
                throw new LocalizedException(
                    __('Product details for %1 have changed. Add the product again before submitting.', $previous['sku'])
                );
            }
        }
    }

    private function prepare(
        Quote $quote,
        Product $product,
        string $qty,
        mixed $options,
        mixed $attributes,
        bool $imported = false
    ): array {
        $product = clone $product;
        $this->assertProduct($product, $quote);
        $this->assertNoFileOptions($product);
        if ($imported && ($product->getTypeId() === 'configurable' || $product->getRequiredOptions())) {
            throw new LocalizedException(__('Open the product page to choose its options and add it to your quote list.'));
        }
        $variantId = $this->variantId($product, $quote, $attributes);
        // Pass only native quantity and option selections across the quote boundary.
        $request = new DataObject([
            'qty' => (float)$qty,
            'options' => $this->options($product, $options),
            'super_attribute' => $attributes,
        ]);
        $line = $quote->addProduct($product, $request);
        if (is_string($line)) {
            throw new LocalizedException(__($line));
        }
        if (!$line instanceof Item || $quote->getHasError() || $quote->getAllVisibleItems() !== [$line]
            || (int)$line->getProductId() !== (int)$product->getId()
        ) {
            throw $this->unavailable();
        }

        $children = array_values($line->getChildren() ?? []);
        if ($variantId !== null && (count($children) !== 1 || (int)$children[0]->getProductId() !== $variantId)) {
            throw $this->unavailable();
        }
        $item = $this->snapshot->line($line, false);
        if ($item['qty'] !== $qty) {
            throw new LocalizedException(__('The requested quantity is unavailable for this product.'));
        }
        return $item + ['target_price' => null, 'buyer_note' => ''];
    }

    private function load(int $id, int $storeId): Product
    {
        if ($id > 0) {
            try {
                $product = $this->products->getById($id, false, $storeId, true);
                if ($product instanceof Product && (int)$product->getId() === $id) {
                    return $product;
                }
            } catch (NoSuchEntityException $e) {
                throw $this->unavailable();
            }
        }
        throw $this->unavailable();
    }

    private function quote(array $scope): Quote
    {
        $quote = $this->quotes->create();
        $quote->setStore($this->stores->getStore($scope['store_id']));
        $quote->setCustomerId($scope['customer_id']);
        if (isset($scope['group_id'])) {
            $quote->setCustomerGroupId($scope['group_id']);
        }
        $quote->setCustomerIsGuest(false);
        $quote->setIsActive(false);
        $quote->setIsMultiShipping(false);
        return $quote;
    }

    private function assertProduct(Product $product, Quote $quote, bool $visible = true): void
    {
        if ((int)$product->getStoreId() !== (int)$quote->getStoreId()
            || (int)$product->getStatus() !== Status::STATUS_ENABLED || $product->getSkipCheckRequiredOption()
            || !in_array((int)$quote->getStore()->getWebsiteId(), array_map('intval', $product->getWebsiteIds()), true)
            || ($visible && !in_array((int)$product->getVisibility(), [
                Visibility::VISIBILITY_IN_CATALOG, Visibility::VISIBILITY_IN_SEARCH, Visibility::VISIBILITY_BOTH,
            ], true))
        ) {
            throw $this->unavailable();
        }
        $types = $visible ? [...self::STANDALONE_TYPES, 'configurable'] : self::STANDALONE_TYPES;
        if (!in_array($product->getTypeId(), $types, true)) {
            throw new LocalizedException(__('Quote requests support simple, virtual and configurable products.'));
        }
        $product->setCustomerGroupId((int)$quote->getCustomerGroupId());
        if (!$product->isSalable()) {
            throw $this->unavailable();
        }
    }

    private function variantId(Product $product, Quote $quote, mixed $attributes): ?int
    {
        if ($product->getTypeId() !== 'configurable' && $attributes === []) {
            return null;
        }
        $type = $product->getTypeInstance();
        if ($product->getTypeId() !== 'configurable' || !$type instanceof Configurable
            || !is_array($attributes) || !$attributes
        ) {
            throw $this->invalidOptions();
        }
        $expected = [];
        foreach ($type->getConfigurableAttributes($product) as $attribute) {
            $expected[] = (int)$attribute->getData('attribute_id');
        }
        if (count($attributes) !== count($expected)) {
            throw $this->invalidOptions();
        }
        foreach ($expected as $id) {
            if (!$this->isId($attributes[$id] ?? null)) {
                throw $this->invalidOptions();
            }
        }
        $variant = $type->getProductByAttributes($attributes, $product);
        if (!$variant instanceof Product || !$variant->getId()) {
            throw $this->unavailable();
        }
        $this->assertNoFileOptions($variant);
        $this->assertProduct(clone $variant, $quote, false);
        return (int)$variant->getId();
    }

    private function options(Product $product, mixed $options): array
    {
        if (!is_array($options) || count($options) > 250) {
            throw $this->invalidOptions();
        }
        foreach ($options as $id => $value) {
            if (!$this->isId($id)) {
                throw $this->invalidOptions();
            }
            $type = $product->getOptionById((int)$id)?->getType();
            $valid = match ($type) {
                'field', 'area' => is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= 4000,
                'drop_down', 'radio' => $value === '' || $this->isId($value),
                'checkbox', 'multiple' => $this->isMultiSelect($value),
                'date', 'date_time', 'time' => $this->isDateOption($value),
                default => false,
            };
            if (!$valid) {
                throw $this->invalidOptions();
            }
        }
        return $options;
    }

    private function isMultiSelect(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 250) {
            return false;
        }
        foreach ($value as $id) {
            if (!$this->isId($id)) {
                return false;
            }
        }
        return count(array_unique($value)) === count($value);
    }

    private function isDateOption(mixed $value): bool
    {
        $keys = ['date', 'year', 'month', 'day', 'hour', 'minute', 'day_part'];
        if (!is_array($value) || array_diff(array_keys($value), $keys)) {
            return false;
        }
        $ranges = ['year' => [1, 9999], 'month' => [1, 12], 'day' => [1, 31], 'hour' => [0, 23], 'minute' => [0, 59]];
        foreach ($value as $part => $number) {
            if ($number === '') {
                continue;
            }
            if ($part === 'date') {
                if (!is_string($number) || !mb_check_encoding($number, 'UTF-8') || mb_strlen($number) > 40) {
                    return false;
                }
            } elseif ($part === 'day_part') {
                if (!in_array($number, ['am', 'pm'], true)) {
                    return false;
                }
            } elseif ((!is_int($number) && !is_string($number)) || !preg_match('/^[0-9]{1,4}$/D', (string)$number)
                || (int)$number < $ranges[$part][0] || (int)$number > $ranges[$part][1]
            ) {
                return false;
            }
        }
        return true;
    }

    private function isId(mixed $value): bool
    {
        return (is_int($value) || is_string($value)) && preg_match('/^[1-9][0-9]{0,9}$/D', (string)$value)
            && (int)$value <= 4294967295;
    }

    private function quantity(mixed $value): string
    {
        if (is_string($value) || is_int($value) || is_float($value)) {
            $value = trim((string)$value);
            if (!str_contains($value, '.')) {
                $formatter = new NumberFormatter($this->locale->getLocale(), NumberFormatter::DECIMAL);
                $value = str_replace($formatter->getSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL), '.', $value);
            }
            if (preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D', $value) && bccomp($value, '0', 4) > 0) {
                return bcadd($value, '0', 4);
            }
        }
        throw new LocalizedException(__('Enter a positive quantity with up to eight whole digits and four decimal places.'));
    }

    private function assertNoFileOptions(Product $product): void
    {
        foreach ($product->getOptions() ?? [] as $option) {
            if ($option->getType() === 'file') {
                throw $this->fileOption();
            }
        }
    }

    private function invalidOptions(): LocalizedException
    {
        return new LocalizedException(__('Choose valid product options before adding this item to your quote list.'));
    }

    private function fileOption(): LocalizedException
    {
        return new LocalizedException(__('Products with file upload options cannot be added to a quote list.'));
    }

    private function unavailable(): LocalizedException
    {
        return new LocalizedException(__('This product is unknown or unavailable for quote requests.'));
    }
}
