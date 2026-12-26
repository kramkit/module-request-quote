<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Basket;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\ScopeInterface;

class Eligibility
{
    private const CONFIG = 'kramkit_requestquote/general/';

    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly CustomerRepositoryInterface $customers,
        private readonly ProductRepositoryInterface $products
    ) {
    }

    /** @param list<int> $productIds IDs of visible quote lines */
    public function assertAllowed(array $productIds, int $storeId, int $customerId): void
    {
        $groups = $this->allowedIds('customer_groups', $storeId, 0);
        if ($groups && !in_array($this->customerGroup($customerId), $groups, true)) {
            throw new LocalizedException(__('Your customer group cannot request quotes in this store.'));
        }
        $categories = $this->allowedIds('categories', $storeId, 1);
        if (!$categories) {
            return;
        }
        foreach (array_unique($productIds) as $id) {
            try {
                $product = $this->products->getById((int)$id, false, $storeId, true);
            } catch (NoSuchEntityException $e) {
                throw $this->categoryUnavailable();
            }
            if (!$product instanceof Product || !array_intersect($categories, $product->getCategoryIds())) {
                throw $this->categoryUnavailable();
            }
        }
    }

    public function assertCategoryAllowed(Product $product, int $storeId): void
    {
        $categories = $this->allowedIds('categories', $storeId, 1);
        if ($categories && !array_intersect($categories, $product->getCategoryIds())) {
            throw $this->categoryUnavailable();
        }
    }

    private function customerGroup(int $customerId): int
    {
        if ($customerId === 0) {
            return GroupInterface::NOT_LOGGED_IN_ID;
        }
        try {
            return (int)$this->customers->getById($customerId)->getGroupId();
        } catch (NoSuchEntityException $e) {
            throw new LocalizedException(__('Sign in again to request a quote.'));
        }
    }

    private function allowedIds(string $key, int $storeId, int $minimum): array
    {
        $value = $this->config->getValue(self::CONFIG . $key, ScopeInterface::SCOPE_STORE, $storeId);
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return [];
        }
        $ids = [];
        if (is_string($value) || is_int($value)) {
            foreach (explode(',', (string)$value) as $id) {
                $id = trim($id);
                if (!preg_match('/^[0-9]{1,10}$/D', $id) || (int)$id < $minimum || (int)$id > 4294967295) {
                    throw $this->invalidConfig();
                }
                $ids[] = (int)$id;
            }
            return $ids;
        }
        throw $this->invalidConfig();
    }

    private function categoryUnavailable(): LocalizedException
    {
        return new LocalizedException(__('One or more products are outside the categories eligible for quote requests.'));
    }

    private function invalidConfig(): LocalizedException
    {
        return new LocalizedException(__('Quote requests are unavailable due to the store eligibility configuration.'));
    }
}
