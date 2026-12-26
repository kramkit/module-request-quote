<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Api\Data\RequestInterface;
use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Api\BuyerRequests;
use KramKit\RequestQuote\Model\Api\CounterLine;
use KramKit\RequestQuote\Model\Api\QuoteRequest;
use KramKit\RequestQuote\Model\Api\TokenAccess;
use KramKit\RequestQuote\Model\CartSnapshot;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Query;
use KramKit\RequestQuote\Model\Workflow;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Api\AttributeTypeResolverInterface;
use Magento\Framework\Cache\FrontendInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Reflection\CustomAttributesProcessor;
use Magento\Framework\Reflection\DataObjectProcessor;
use Magento\Framework\Reflection\ExtensionAttributesProcessor;
use Magento\Framework\Reflection\FieldNamer;
use Magento\Framework\Reflection\MethodsMap;
use Magento\Framework\Reflection\TypeCaster;
use Magento\Framework\Reflection\TypeProcessor;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

final class BuyerRequestsApiTest extends TestCase
{
    public function testBuyerScopeComesFromCustomerTokenAndCurrentStore(): void
    {
        self::assertSame(['store_id' => 3, 'customer_id' => 11], $this->tokenAccess(2, 2)->buyer());
    }

    public function testTokenFromAnotherWebsiteCannotAccessRequests(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->tokenAccess(2, 3)->buyer();
    }

    public function testAdminContextCannotAssumeBuyerIdentity(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->tokenAccess(2, 2, UserContextInterface::USER_TYPE_ADMIN)->buyer();
    }

    public function testSessionAccessCannotCallTheApiService(): void
    {
        $api = new BuyerRequests(
            $this->createStub(Access::class),
            $this->createStub(Query::class),
            $this->createStub(CartSnapshot::class),
            $this->createStub(Workflow::class)
        );
        $this->expectException(AuthorizationException::class);
        $api->getList();
    }

    public function testApiCannotAcceptAnOffer(): void
    {
        $workflow = $this->createMock(Workflow::class);
        $workflow->expects($this->never())->method('respond');
        $api = new BuyerRequests(
            $this->createStub(TokenAccess::class),
            $this->createStub(Query::class),
            $this->createStub(CartSnapshot::class),
            $workflow
        );
        $this->expectException(InputException::class);
        $api->respond(12, 2, 'accept');
    }

    public function testCounterLinesReachWorkflowInOrderIncludingDuplicates(): void
    {
        $first = (new CounterLine())->setItemId(15)->setUnitPrice('9.2500');
        $second = (new CounterLine())->setItemId(15)->setNote('Earlier?');
        $workflow = $this->createMock(Workflow::class);
        $workflow->expects(self::once())->method('respond')->with(12, 2, 'counter', '', [
            ['item_id' => 15, 'unit_price' => '9.2500'],
            ['item_id' => 15, 'note' => 'Earlier?'],
        ]);
        $query = $this->createStub(Query::class);
        $query->method('getForBuyer')->willReturn(['request_id' => 12]);
        $api = new BuyerRequests($this->createStub(TokenAccess::class), $query,
            $this->createStub(CartSnapshot::class), $workflow);
        $api->respond(12, 2, 'counter', '', [$first, $second]);
    }

    public function testNativeSerializationOmitsPrivateAndInternalFields(): void
    {
        $fieldNamer = new FieldNamer();
        $methods = new MethodsMap(
            $this->createStub(FrontendInterface::class),
            new TypeProcessor(),
            $this->createStub(AttributeTypeResolverInterface::class),
            $fieldNamer
        );
        $serializer = new Json();
        (new \ReflectionProperty(MethodsMap::class, 'serializer'))->setValue($methods, $serializer);
        $processor = new DataObjectProcessor(
            $methods,
            new TypeCaster($serializer),
            $fieldNamer,
            $this->createStub(CustomAttributesProcessor::class),
            $this->createStub(ExtensionAttributesProcessor::class)
        );
        $request = new QuoteRequest([
            'request_id' => '12',
            'status' => 'offered',
            'origin' => 'cart',
            'currency' => 'EUR',
            'version' => '2',
            'subtotal' => '12.5000',
            'created_at' => '2026-01-17 10:00:00',
            'updated_at' => '2026-01-17 11:00:00',
            'expires_at' => '2026-02-17 11:00:00',
            'customer_id' => 11,
            'guest_id' => 4,
            'owner_id' => 19,
            'submission_key' => 'private',
            'items' => [[
                'item_id' => '15', 'product_id' => '16', 'sku' => 'TEST-1', 'name' => 'Element',
                'options' => '', 'qty' => '1.2500', 'unit_price' => '10.0000', 'row_total' => '12.5000',
                'selection' => 'private', 'cost' => '2.000000',
            ]],
            'history' => [[
                'version' => '2', 'action' => 'offer', 'message' => 'Offer ready', 'actor_id' => 19,
                'created_at' => '2026-01-17 11:00:00', 'expires_at' => '2026-02-17 11:00:00', 'subtotal' => '12.5000',
                'counter_lines' => [15 => ['unit_price' => '9.2500', 'note' => 'Earlier?', 'private' => 'secret']],
            ]],
        ]);

        $output = $processor->buildOutputDataArray($request, RequestInterface::class);
        self::assertSame(12, $output['request_id']);
        self::assertSame(['counter', 'decline'], $output['available_actions']);
        self::assertSame('1.2500', $output['items'][0]['qty']);
        self::assertSame('Offer ready', $output['history'][0]['message']);
        self::assertSame(15, $output['items'][0]['item_id']);
        self::assertSame(['item_id' => 15, 'unit_price' => '9.2500', 'note' => 'Earlier?'],
            $output['history'][0]['counter_lines'][0]);
        foreach (['customer_id', 'guest_id', 'owner_id', 'submission_key'] as $field) {
            self::assertArrayNotHasKey($field, $output);
        }
        self::assertArrayNotHasKey('selection', $output['items'][0]);
        self::assertArrayNotHasKey('cost', $output['items'][0]);
        self::assertArrayNotHasKey('actor_id', $output['history'][0]);
    }

    private function tokenAccess(
        int $customerWebsite,
        int $storeWebsite,
        int $userType = UserContextInterface::USER_TYPE_CUSTOMER
    ): TokenAccess {
        $users = $this->createStub(UserContextInterface::class);
        $users->method('getUserId')->willReturn(11);
        $users->method('getUserType')->willReturn($userType);
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getWebsiteId')->willReturn($customerWebsite);
        $customers = $this->createStub(CustomerRepositoryInterface::class);
        $customers->method('getById')->willReturn($customer);
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(3);
        $store->method('getWebsiteId')->willReturn($storeWebsite);
        $store->method('getIsActive')->willReturn(true);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturnCallback(static fn (?int $id): bool => $id === 3);
        return new TokenAccess($users, $customers, $stores, $config);
    }
}
