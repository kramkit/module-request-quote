<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Payment\Gateway;
use KramKit\RequestQuote\Model\Payment\Settings;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class HostedGatewayTest extends TestCase
{
    private const STORE_ID = 2;
    private const ACCOUNT = ['object' => 'account', 'id' => 'acct_fixture', 'charges_enabled' => false];

    protected function setUp(): void
    {
        if (!interface_exists(ClientInterface::class)) {
            self::markTestSkipped('Install the optional Stripe SDK to test its HTTP transport.');
        }
    }

    #[DataProvider('accounts')]
    public function testReadinessChecksTheProviderAccount(
        bool $test,
        string $key,
        array $account,
        bool $configured,
        bool $ready
    ): void {
        $transport = $this->createMock(ClientInterface::class);
        $transport->expects($configured ? self::once() : self::never())->method('request')
            ->with('get', 'https://api.stripe.com/v1/account')
            ->willReturn([json_encode($account, JSON_THROW_ON_ERROR), 200, []]);
        ApiRequestor::setHttpClient($transport);

        self::assertSame($ready, $this->gateway($test, $key)->ready(self::STORE_ID));
    }

    public static function accounts(): array
    {
        $active = array_replace(self::ACCOUNT, ['charges_enabled' => true]);
        return [
            'unclaimed sandbox' => [true, 'rkcs_test_fixture', self::ACCOUNT, true, true],
            'sandbox with enabled charges' => [true, 'rkcs_test_fixture', $active, true, true],
            'sandbox without account id' => [true, 'rkcs_test_fixture', ['object' => 'account', 'charges_enabled' => false], true, false],
            'sandbox with malformed account id' => [true, 'rkcs_test_fixture', array_replace($active, ['id' => 'acct_']), true, false],
            'sandbox without charge status' => [true, 'rkcs_test_fixture', ['object' => 'account', 'id' => 'acct_fixture'], true, false],
            'sandbox with a different response object' => [true, 'rkcs_test_fixture', array_replace(self::ACCOUNT, ['object' => 'customer']), true, false],
            'sandbox key in live mode' => [false, 'rkcs_test_fixture', $active, false, false],
            'generic restricted key' => [true, 'rk_test_fixture', $active, false, false],
            'standard test account disabled' => [true, 'sk_test_fixture', self::ACCOUNT, true, false],
            'standard test account enabled' => [true, 'sk_test_fixture', $active, true, true],
            'live account disabled' => [false, 'sk_live_fixture', self::ACCOUNT, true, false],
            'live account enabled' => [false, 'sk_live_fixture', $active, true, true],
        ];
    }

    public function testCheckoutRequestUsesTheCardAllowlist(): void
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport->expects(self::once())->method('request')->with(
            'post',
            'https://api.stripe.com/v1/checkout/sessions',
            self::callback(static fn(array $headers): bool => in_array('Idempotency-Key: rfq-offer-fixture', $headers, true)),
            self::callback(static fn(array $params): bool => ($params['allowed_payment_method_types'] ?? null) === ['card']
                && ($params['adaptive_pricing']['enabled'] ?? null) === 'false'
                && $params['success_url'] === 'https://store.example.test/quote?rfq_return=1'
                && $params['cancel_url'] === 'https://store.example.test/quote'
                && !array_key_exists('payment_method_types', $params))
        )->willReturn(['{"object":"checkout.session","id":"cs_test_fixture"}', 200, []]);
        ApiRequestor::setHttpClient($transport);
        $key = 'rkcs_test_fixture';
        $session = $this->gateway(true, $key)->session([
            'store_id' => self::STORE_ID, 'live' => false, 'session_id' => null,
            'key_hash' => hash('sha256', $key), 'created_at' => gmdate('Y-m-d H:i:s'),
            'reference' => 'offer-fixture', 'order_id' => 12,
        ], 7, 1234, 'USD');
        self::assertSame('cs_test_fixture', $session['id']);
    }

    public function testSandboxKeyCannotRetrieveAnExistingLiveSession(): void
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport->expects(self::never())->method('request');
        ApiRequestor::setHttpClient($transport);
        $this->expectException(LocalizedException::class);
        $this->gateway(false, 'rkcs_test_fixture')->session([
            'store_id' => self::STORE_ID, 'live' => true, 'session_id' => 'cs_live_fixture',
        ], 7, 1234, 'USD');
    }

    private function gateway(bool $test, string $key): Gateway
    {
        $prefix = 'kramkit_requestquote/stripe/';
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnMap([
            [$prefix . 'enabled', ScopeInterface::SCOPE_STORE, self::STORE_ID, true],
            [$prefix . 'test', ScopeInterface::SCOPE_STORE, self::STORE_ID, $test],
        ]);
        $config->method('getValue')->willReturnMap([
            [$prefix . 'secret', ScopeInterface::SCOPE_STORE, self::STORE_ID, $key],
            [$prefix . 'webhook', ScopeInterface::SCOPE_STORE, self::STORE_ID, 'whsec_fixture'],
        ]);
        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturn('https://store.example.test/');
        $store->method('getUrl')->willReturn('https://store.example.test/quote');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        return new Gateway(new Settings($config), $stores);
    }
}
