<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Basket\Eligibility;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;

final class BasketEligibilityTest extends TestCase
{
    public function testEmptyStoreRulesAvoidLoadingCustomersAndProducts(): void
    {
        $customers = $this->createMock(CustomerRepositoryInterface::class);
        $customers->expects(self::never())->method('getById');
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::never())->method('getById');

        (new Eligibility($this->config(), $customers, $products))->assertAllowed([15], 4, 113);
    }

    public function testRequiresDirectAssignmentOfEveryVisibleProductInTheStoreScope(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getCategoryIds')->willReturn(['5', '12']);
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::once())->method('getById')->with(15, false, 4, true)->willReturn($product);

        (new Eligibility($this->config('2, 8', '4, 12'), $this->customer(8), $products))
            ->assertAllowed([15, 15], 4, 113);
    }

    public function testRejectsOtherGroupsBeforeLoadingProducts(): void
    {
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::never())->method('getById');
        $this->expectExceptionMessage('Your customer group cannot request quotes');

        (new Eligibility($this->config('2, 8', '12'), $this->customer(9), $products))->assertAllowed([15], 4, 113);
    }

    public function testRejectsProductOutsideTheConfiguredAssignments(): void
    {
        $product = $this->createStub(Product::class);
        $product->method('getCategoryIds')->willReturn([5]);
        $products = $this->createStub(ProductRepositoryInterface::class);
        $products->method('getById')->willReturn($product);
        $this->expectExceptionMessage('outside the categories eligible for quote requests');

        (new Eligibility($this->config('2', '12'), $this->customer(2), $products))->assertAllowed([15], 4, 113);
    }

    public function testDoesNotWidenInvalidRules(): void
    {
        $this->expectException(LocalizedException::class);
        (new Eligibility(
            $this->config(null, '1, invalid'),
            $this->createStub(CustomerRepositoryInterface::class),
            $this->createStub(ProductRepositoryInterface::class)
        ))->assertAllowed([15], 4, 113);
    }

    private function config(?string $groups = null, ?string $categories = null): ScopeConfigInterface
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnMap([
            ['kramkit_requestquote/general/customer_groups', ScopeInterface::SCOPE_STORE, 4, $groups],
            ['kramkit_requestquote/general/categories', ScopeInterface::SCOPE_STORE, 4, $categories],
        ]);
        return $config;
    }

    private function customer(int $groupId): CustomerRepositoryInterface
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getGroupId')->willReturn($groupId);
        $customers = $this->createMock(CustomerRepositoryInterface::class);
        $customers->expects(self::once())->method('getById')->with(113)->willReturn($customer);
        return $customers;
    }
}
