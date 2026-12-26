<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Checkout\AddressBook;
use KramKit\RequestQuote\Model\Checkout\Agreements;
use KramKit\RequestQuote\Model\Checkout\DeliverySchedule;
use KramKit\RequestQuote\Model\Checkout\Options;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Payment\Model\Checks\ZeroTotal;
use Magento\Payment\Model\Method\AbstractMethod;
use Magento\Payment\Model\MethodInterface;
use Magento\Payment\Model\MethodList;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Address\Rate;
use Magento\Quote\Model\Quote\Payment;
use PHPUnit\Framework\TestCase;

final class CheckoutOptionsTest extends TestCase
{
    public function testAddressChangeSelectsAnAvailableRateAndRecollectsBeforePaymentImport(): void
    {
        [$options, $quote, $shipping, $payment] = $this->checkout();
        $shipping->expects(self::exactly(2))->method('getAllShippingRates')->willReturn([
            $this->rate('flat_regular', 7),
            $this->rate('flat_error', 0, 'Unavailable'),
        ]);
        $payment->expects(self::once())->method('importData')->with([
            'method' => 'banktransfer',
            'checks' => [
                AbstractMethod::CHECK_USE_CHECKOUT,
                AbstractMethod::CHECK_USE_FOR_COUNTRY,
                AbstractMethod::CHECK_USE_FOR_CURRENCY,
                AbstractMethod::CHECK_ORDER_TOTAL_MIN_MAX,
            ],
        ])->willReturnCallback(function () use ($quote, $shipping, $payment) {
            self::assertSame('flat_regular', $shipping->getShippingMethod());
            self::assertSame('banktransfer', $shipping->getPaymentMethod());
            self::assertFalse($quote->getTotalsCollectedFlag());
            return $payment->setMethod('banktransfer');
        });
        $quote->expects(self::exactly(2))->method('collectTotals');

        $result = $options->apply($quote, ['shipping_id' => '23', 'shipping_method' => 'obsolete_rate'], false);

        self::assertSame('', $result['notice']);
        self::assertSame(['flat_regular' => 'Shipping - Standard (€7.00)'], $result['shipping_methods']);
        self::assertSame(['banktransfer' => 'Bank transfer'], $result['payment_methods']);
        self::assertSame([17 => 'Saved billing', 23 => 'Saved shipping'], $result['addresses']);
        self::assertSame([
            'billing_id' => 17,
            'shipping_id' => 23,
            'shipping_method' => 'flat_regular',
            'payment_method' => 'banktransfer',
        ], $result['choices']);
    }

    public function testStrictCheckoutRejectsAnUnavailableDeliveryChoice(): void
    {
        [$options, $quote, $shipping, $payment] = $this->checkout();
        $shipping->expects(self::once())->method('getAllShippingRates')->willReturn([$this->rate('flat_regular', 7)]);
        $payment->expects(self::never())->method('importData');
        $this->expectException(LocalizedException::class);

        $options->apply($quote, [
            'billing_id' => 17,
            'shipping_id' => 23,
            'shipping_method' => 'obsolete_rate',
            'payment_method' => 'banktransfer',
        ], true);
    }

    public function testPreviewWithNoDeliveryRatesReturnsAPlainNotice(): void
    {
        [$options, $quote, $shipping, $payment] = $this->checkout();
        $shipping->expects(self::once())->method('getAllShippingRates')->willReturn([
            $this->rate('flat_error', 0, 'Unavailable'),
        ]);
        $payment->expects(self::never())->method('importData');

        $result = $options->apply($quote, [], false);

        self::assertNotSame('', $result['notice']);
        self::assertSame([], $result['shipping_methods']);
        self::assertSame('', $result['choices']['shipping_method']);
    }

    public function testVirtualCheckoutUsesBillingAndOmitsDelivery(): void
    {
        [$options, $quote, $shipping, $payment] = $this->checkout(true);
        $quote->expects(self::never())->method('getShippingAddress');
        $shipping->expects(self::never())->method('getAllShippingRates');
        $payment->expects(self::once())->method('importData')->willReturnCallback(
            static fn () => $payment->setMethod('banktransfer')
        );

        $result = $options->apply($quote, ['billing_id' => 17, 'payment_method' => 'banktransfer'], true);

        self::assertTrue($result['virtual']);
        self::assertSame([], $result['shipping_methods']);
        self::assertSame(0, $result['choices']['shipping_id']);
        self::assertSame('', $result['choices']['shipping_method']);
        self::assertSame('', $result['notice']);
    }

    public function testStrictCheckoutDoesNotSubstitutePaymentWhenNativeImportRejectsIt(): void
    {
        [$options, $quote, $shipping, $payment] = $this->checkout(true);
        $shipping->expects(self::never())->method('getAllShippingRates');
        $payment->expects(self::once())->method('importData')->willThrowException(
            new LocalizedException(__('Payment is unavailable.'))
        );
        $this->expectException(LocalizedException::class);

        $options->apply($quote, ['billing_id' => 17, 'payment_method' => 'banktransfer'], true);
    }

    public function testRequiredDeliveryDateBlocksPreviewWhenNoOtherMethodExists(): void
    {
        [$options, $quote, $shipping, $payment] = $this->checkout(scheduled: '');
        $shipping->expects(self::once())->method('getAllShippingRates')->willReturn([$this->rate('flat_regular', 7)]);
        $payment->expects(self::never())->method('importData');

        $result = $options->apply($quote, [], false);

        self::assertStringContainsString('scheduled date', $result['notice']);
        self::assertSame([], $result['shipping_methods']);
    }

    public function testRequiredDeliveryDateLeavesUnrestrictedAlternativesAtBothRateChecks(): void
    {
        [$options, $quote, $shipping, $payment] = $this->checkout(scheduled: 'express_pickup, flat_regular');
        $shipping->expects(self::exactly(2))->method('getAllShippingRates')->willReturn([
            $this->rate('flat_regular', 7),
            $this->rate('free_regular', 0),
        ]);
        $payment->expects(self::once())->method('importData')->willReturnCallback(
            static fn () => $payment->setMethod('banktransfer')
        );

        $result = $options->apply($quote, ['shipping_method' => 'flat_regular'], false);

        self::assertSame(['free_regular'], array_keys($result['shipping_methods']));
        self::assertSame('free_regular', $result['choices']['shipping_method']);
        self::assertSame('', $result['notice']);
    }

    public function testStrictCheckoutRejectsANewlyScheduledRateWithoutSubstitution(): void
    {
        [$options, $quote, $shipping, $payment] = $this->checkout(scheduled: 'flat_regular');
        $shipping->expects(self::once())->method('getAllShippingRates')->willReturn([
            $this->rate('flat_regular', 7),
            $this->rate('free_regular', 0),
        ]);
        $payment->expects(self::never())->method('importData');
        $this->expectException(LocalizedException::class);

        $options->apply($quote, [
            'billing_id' => 17,
            'shipping_id' => 23,
            'shipping_method' => 'flat_regular',
            'payment_method' => 'banktransfer',
        ], true);
    }

    private function checkout(bool $virtual = false, ?string $scheduled = null): array
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getDefaultBilling')->willReturn('17');
        $customer->method('getDefaultShipping')->willReturn('23');
        $billing = $this->createStub(Address::class);
        $shipping = $this->getMockBuilder(Address::class)->disableOriginalConstructor()
            ->onlyMethods(['getAllShippingRates'])->getMock();
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()->onlyMethods([
            'getCustomer', 'isVirtual', 'getBillingAddress', 'getShippingAddress', 'getPayment',
            'collectTotals', 'setBillingAddress', 'setShippingAddress', 'getStoreId',
        ])->getMock();
        $quote->expects(self::once())->method('getCustomer')->willReturn($customer);
        $quote->method('isVirtual')->willReturn($virtual);
        $quote->method('getBillingAddress')->willReturn($billing);
        $quote->method('getShippingAddress')->willReturn($shipping);
        $quote->method('getStoreId')->willReturn(3);
        $quote->setQuoteCurrencyCode('EUR');
        $quote->setBaseGrandTotal(90);

        $bank = $this->createStub(MethodInterface::class);
        $bank->method('getCode')->willReturn('banktransfer');
        $bank->method('getTitle')->willReturn('Bank transfer');
        $online = $this->createStub(MethodInterface::class);
        $online->method('getCode')->willReturn('credit_card');
        $list = $this->createStub(MethodList::class);
        $list->method('getAvailableMethods')->willReturn([$online, $bank]);

        $payment = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()
            ->onlyMethods(['importData', 'getMethodInstance'])->getMock();
        $payment->method('getMethodInstance')->willReturn($bank);
        $quote->method('getPayment')->willReturn($payment);

        $book = $this->createStub(AddressBook::class);
        $book->method('getAvailable')->willReturn([
            17 => ['address' => $billing, 'label' => 'Saved billing'],
            23 => ['address' => $shipping, 'label' => 'Saved shipping'],
        ]);
        $agreements = $this->createStub(Agreements::class);
        $agreements->method('getForStore')->willReturn([]);
        $price = $this->createStub(PriceCurrencyInterface::class);
        $price->method('convertAndFormat')->willReturnCallback(
            static fn (float $amount): string => '€' . number_format($amount, 2)
        );

        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturnMap([['KramKit_DeliveryDate', $scheduled !== null]]);
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnMap([
            ['kramkit_deliverydate/general/enabled', 'store', 3, true],
            ['kramkit_deliverydate/general/required', 'store', 3, true],
        ]);
        $config->method('getValue')->willReturnMap([['kramkit_deliverydate/general/methods', 'store', 3, $scheduled]]);
        $schedule = new DeliverySchedule($modules, $config);
        $options = new Options($book, $agreements, $price, $list, new ZeroTotal(), $schedule);
        return [$options, $quote, $shipping, $payment];
    }

    private function rate(string $code, float $amount, string $error = ''): Rate
    {
        $rate = (new \ReflectionClass(Rate::class))->newInstanceWithoutConstructor();
        $rate->setCode($code);
        $rate->setCarrier('flat');
        $rate->setMethod('regular');
        $rate->setCarrierTitle('Shipping');
        $rate->setMethodTitle('Standard');
        $rate->setPrice($amount);
        $rate->setErrorMessage($error);
        return $rate;
    }
}
