<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Payment\Method;
use KramKit\RequestQuote\Model\Payment\Protocol;
use Magento\Framework\DataObject;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config as OrderConfig;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[AllowMockObjectsWithoutExpectations]
class HostedProtocolTest extends TestCase
{
    private const RECORD = ['session_id' => 'cs_test_ABC123', 'live' => 0, 'reference' => 'order-ref'];
    private const SESSION = [
        'id' => 'cs_test_ABC123', 'livemode' => false, 'client_reference_id' => 'order-ref',
        'mode' => 'payment', 'amount_total' => 1234, 'currency' => 'eur',
        'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_ABC123',
    ];

    public function testBoundPaidAndUnpaidStates(): void
    {
        self::assertSame('paid', Protocol::status(self::SESSION, self::RECORD, 1234, 'EUR'));
        self::assertSame('open', Protocol::status(array_replace(self::SESSION, ['status' => 'open', 'payment_status' => 'unpaid']), self::RECORD, 1234, 'EUR'));
        self::assertSame('expired', Protocol::status(array_replace(self::SESSION, ['status' => 'expired', 'payment_status' => 'unpaid']), self::RECORD, 1234, 'EUR'));
        self::assertSame('checking', Protocol::status(array_replace(self::SESSION, ['payment_intent' => 'pi_bad-identity']), self::RECORD, 1234, 'EUR'));
        self::assertSame('checking', Protocol::status(array_replace(self::SESSION, ['payment_status' => 'unpaid']), self::RECORD, 1234, 'EUR'));
        self::assertSame('paid', Protocol::status(self::SESSION, array_replace(self::RECORD, ['session_id' => null]), 1234, 'EUR'));
    }

    #[DataProvider('mismatchedSessions')]
    public function testRejectsMismatchedOrReplayedSession(array $changes, array $recordChanges = []): void
    {
        $this->expectException(LocalizedException::class);
        Protocol::status(array_replace(self::SESSION, $changes), array_replace(self::RECORD, $recordChanges), 1234, 'EUR');
    }

    public static function mismatchedSessions(): array
    {
        return [
            'invalid id' => [['id' => 'cs_test_bad-id']],
            'different session replay' => [['id' => 'cs_test_OTHER']],
            'live mode mismatch' => [['livemode' => true]],
            'different order reference' => [['client_reference_id' => 'other-order']],
            'subscription mode' => [['mode' => 'subscription']],
            'different total' => [['amount_total' => 1235]],
            'string total' => [['amount_total' => '1234']],
            'different currency' => [['currency' => 'usd']],
            'test prefix with live fields' => [['livemode' => true], ['live' => 1]],
            'live prefix with test fields' => [['id' => 'cs_live_ABC123'], ['session_id' => 'cs_live_ABC123']],
        ];
    }

    #[DataProvider('amounts')]
    public function testCurrencyAndAmountEligibility(string $currency, string $amount, bool $eligible, ?int $cents): void
    {
        self::assertSame($eligible, Protocol::eligible($currency, $amount));
        if ($eligible) {
            self::assertSame($cents, Protocol::cents($currency, $amount));
        } else {
            $this->expectException(LocalizedException::class);
            Protocol::cents($currency, $amount);
        }
    }

    public static function amounts(): array
    {
        return [
            ['EUR', '12.3400', true, 1234], ['USD', '1', true, 100],
            ['EUR', '0.99', false, null], ['EUR', '1.001', false, null],
            ['EUR', '-1.00', false, null], ['EUR', '1e2', false, null],
            ['JPY', '12.00', false, null], ['eur', '12.00', false, null],
        ];
    }

    public function testRedirectAllowsOnlyHostedCheckoutOrigin(): void
    {
        $url = 'https://checkout.stripe.com/c/pay/cs_test_ABC123#fragment';
        self::assertSame($url, Protocol::redirect($url));
        $sandbox = 'https://checkout.stripe.com/g/pay/cs_test_ABC123#fragment';
        self::assertSame($sandbox, Protocol::redirect($sandbox, 'cs_test_ABC123'));
    }

    public function testRejectsDifferentCheckoutSessionInTheRedirect(): void
    {
        $this->expectException(LocalizedException::class);
        Protocol::redirect('https://checkout.stripe.com/g/pay/cs_test_other#safe', 'cs_test_expected');
    }

    #[DataProvider('untrustedRedirects')]
    public function testRejectsUntrustedRedirects(mixed $url): void
    {
        $this->expectException(LocalizedException::class);
        Protocol::redirect($url);
    }

    public static function untrustedRedirects(): array
    {
        return [[null], ['http://checkout.stripe.com/c/pay/cs_test_ABC'],
            ['https://checkout.stripe.com.evil.test/c/pay/cs_test_ABC'],
            ['https://checkout.stripe.com@evil.test/c/pay/cs_test_ABC'],
            ['https://checkout.stripe.com/c/pay/../other'],
            ['https://checkout.stripe.com/g/pay/not_a_session'],
            ['https://checkout.stripe.com/g/pay/cs_test_ABC/other'],
            ['https://checkout.stripe.com/g/pay/cs_test_ABC%2Fother'],
            ['https://checkout.stripe.com/f/pay/cs_test_ABC'],
            ["https://checkout.stripe.com/c/pay/cs_test_ABC\nLocation: https://evil.test"]];
    }

    public function testMethodRequiresInactiveConfirmedQuoteAndEligibleAmount(): void
    {
        $method = $this->getMockBuilder(Method::class)->disableOriginalConstructor()->onlyMethods(['isActive'])->getMock();
        $method->method('isActive')->willReturn(true);
        (new ReflectionProperty($method, '_eventManager'))->setValue($method, $this->createStub(ManagerInterface::class));
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()->onlyMethods(['getIsActive', 'getStoreId', 'getAllVisibleItems'])->getMock();
        $quote->method('getIsActive')->willReturn(false);
        $quote->method('getStoreId')->willReturn(1);
        $item = new DataObject(['product' => new DataObject(['is_virtual' => false]), 'qty' => '1.0000']);
        $quote->method('getAllVisibleItems')->willReturn([$item]);
        $quote->setData(['kramkit_rfq_id' => 7, 'kramkit_rfq_allow_card' => 1, 'quote_currency_code' => 'EUR', 'grand_total' => '12.34']);
        self::assertTrue((bool)$method->isAvailable($quote));
        $item->setData('qty', '0.5000');
        self::assertFalse((bool)$method->isAvailable($quote));
        $item->setData('qty', '1.0001');
        self::assertFalse((bool)$method->isAvailable($quote));
        $item->getProduct()->setData('is_virtual', true);
        self::assertTrue((bool)$method->isAvailable($quote));
        $quote->setData('kramkit_rfq_allow_card', 0);
        self::assertFalse((bool)$method->isAvailable($quote));
        $quote->setData('kramkit_rfq_allow_card', 1);
        $quote->setData('kramkit_rfq_id', null);
        self::assertFalse((bool)$method->isAvailable($quote));
        $quote->setData('kramkit_rfq_id', 7);
        $quote->setData('quote_currency_code', 'JPY');
        self::assertFalse((bool)$method->isAvailable($quote));
        self::assertFalse((bool)$method->isAvailable(null));
    }

    public function testMethodInitializesOnlyConfirmedQuoteOrders(): void
    {
        $method = $this->getMockBuilder(Method::class)->disableOriginalConstructor()->onlyMethods(['getInfoInstance'])->getMock();
        $payment = $this->createStub(Payment::class);
        $order = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->onlyMethods(['getConfig'])->getMock();
        $order->setData('kramkit_rfq_id', 7);
        $config = $this->createStub(OrderConfig::class);
        $config->method('getStateDefaultStatus')->willReturn('pending_payment');
        $order->method('getConfig')->willReturn($config);
        $payment->method('getOrder')->willReturn($order);
        $method->method('getInfoInstance')->willReturn($payment);
        $state = new DataObject();
        self::assertSame($method, $method->initialize('authorize', $state));
        self::assertSame(Order::STATE_PENDING_PAYMENT, $state->getData('state'));
        self::assertSame('pending_payment', $state->getData('status'));
        self::assertFalse($state->getData('is_notified'));
        $order->setData('kramkit_rfq_id', null);
        $this->expectException(LocalizedException::class);
        $method->initialize('authorize', new DataObject());
    }
}
