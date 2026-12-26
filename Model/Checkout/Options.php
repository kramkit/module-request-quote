<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Checkout;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Payment\Model\Checks\ZeroTotal;
use Magento\Payment\Model\Method\AbstractMethod;
use Magento\Payment\Model\MethodList;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;

class Options
{
    private const METHODS = ['checkmo', 'banktransfer', 'cashondelivery', \KramKit\RequestQuote\Model\Payment\Method::CODE];

    public function __construct(
        private readonly AddressBook $addressBook,
        private readonly Agreements $agreements,
        private readonly PriceCurrencyInterface $priceCurrency,
        private readonly MethodList $methodList,
        private readonly ZeroTotal $zeroTotal,
        private readonly DeliverySchedule $schedule
    ) {
    }

    public function apply(Quote $quote, array $choices, bool $strict): array
    {
        $addresses = $this->addressBook->getAvailable($quote);
        $virtual = (bool)$quote->isVirtual();
        $result = [
            'addresses' => array_map(static fn (array $address): string => $address['label'], $addresses),
            'virtual' => $virtual,
            'shipping_methods' => [],
            'payment_methods' => [],
            'choices' => ['billing_id' => 0, 'shipping_id' => 0, 'shipping_method' => '', 'payment_method' => ''],
            'agreements' => $this->agreements->getForStore((int)$quote->getStoreId()),
            'notice' => '',
        ];
        if (!$addresses) {
            return $this->unavailable(
                $result,
                __('Add a valid saved address to your address book to continue.'),
                $strict
            );
        }
        if ($virtual && $strict
            && (!in_array($choices['shipping_id'] ?? 0, [0, '0', ''], true) || ($choices['shipping_method'] ?? '') !== '')
        ) {
            throw new LocalizedException(__('Delivery choices have changed. Review the offer checkout again.'));
        }

        $customer = $quote->getCustomer();
        $billingId = $this->addressId($choices['billing_id'] ?? null, $customer->getDefaultBilling(), $addresses, $strict);
        $result['choices']['billing_id'] = $billingId;
        $quote->setBillingAddress($addresses[$billingId]['address']);
        $address = $quote->getBillingAddress();

        if (!$virtual) {
            $shippingId = $this->addressId(
                $choices['shipping_id'] ?? null,
                $customer->getDefaultShipping(),
                $addresses,
                $strict
            );
            $result['choices']['shipping_id'] = $shippingId;
            $quote->setShippingAddress($addresses[$shippingId]['address']);
            $address = $quote->getShippingAddress();
            $address->setLimitCarrier(null);
            $address->setShippingMethod('');
            $address->setCollectShippingRates(true);
        }

        $this->collectTotals($quote);
        if (!$virtual) {
            $rates = $this->shippingMethods($quote, $address);
            $result['shipping_methods'] = $this->schedule->available((int)$quote->getStoreId(), $rates);
            if ($rates && !$result['shipping_methods']) {
                return $this->unavailable(
                    $result,
                    __('All delivery services require a scheduled date. Contact the seller to arrange delivery.'),
                    $strict
                );
            }
            $shippingMethod = $this->choose($choices['shipping_method'] ?? null, $result['shipping_methods'], $strict);
            if ($shippingMethod === '') {
                $message = $result['shipping_methods']
                    ? __('The selected delivery service is no longer available.')
                    : __('No delivery service is available for this address.');
                return $this->unavailable($result, $message, $strict);
            }
            $result['choices']['shipping_method'] = $shippingMethod;
            $address->setShippingMethod($shippingMethod);
            $this->collectTotals($quote);
        }

        $result['payment_methods'] = $this->paymentMethods($quote);
        $chosenPayment = $this->choose($choices['payment_method'] ?? null, $result['payment_methods'], $strict);
        while ($chosenPayment !== '') {
            if ($this->importPayment($quote, $address, $chosenPayment)) {
                $result['choices']['payment_method'] = $chosenPayment;
                break;
            }

            unset($result['payment_methods'][$chosenPayment]);
            $chosenPayment = $this->choose(null, $result['payment_methods'], $strict);
        }
        if ($result['choices']['payment_method'] === '') {
            return $this->unavailable($result, __('No eligible payment method is available.'), $strict);
        }

        if (!$virtual) {
            $result['shipping_methods'] = $this->schedule->available(
                (int)$quote->getStoreId(),
                $this->shippingMethods($quote, $address)
            );
            if (!isset($result['shipping_methods'][$result['choices']['shipping_method']])) {
                return $this->unavailable(
                    $result,
                    __('This delivery service is no longer available. Choose another delivery service.'),
                    $strict
                );
            }
        }
        return $result;
    }

    public function validateAgreements(array $agreements, array $selected): void
    {
        $this->agreements->validate($agreements, $selected);
    }

    private function addressId(mixed $requestedId, mixed $defaultId, array $addresses, bool $strict): int
    {
        if ((is_int($requestedId) || (is_string($requestedId) && (string)(int)$requestedId === $requestedId))
            && isset($addresses[(int)$requestedId])
        ) {
            return (int)$requestedId;
        }
        if ($strict) {
            throw new LocalizedException(__('The selected saved address is no longer available.'));
        }

        $defaultId = (int)$defaultId;
        return isset($addresses[$defaultId]) ? $defaultId : array_key_first($addresses);
    }

    private function collectTotals(Quote $quote): void
    {
        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
    }

    /** @return array<string, string> */
    private function shippingMethods(Quote $quote, Address $address): array
    {
        $methods = [];
        foreach ($address->getAllShippingRates() as $rate) {
            if (!$rate->getCarrier() || !$rate->getMethod() || !$rate->getCode()
                || $rate->getErrorMessage() || !is_numeric($rate->getPrice())
                || !is_finite((float)$rate->getPrice()) || (float)$rate->getPrice() < 0
            ) {
                continue;
            }

            $title = trim($rate->getCarrierTitle() . ' - ' . $rate->getMethodTitle(), ' -');
            $amount = $this->priceCurrency->convertAndFormat(
                (float)$rate->getPrice(),
                false,
                PriceCurrencyInterface::DEFAULT_PRECISION,
                $quote->getStoreId(),
                $quote->getQuoteCurrencyCode()
            );
            $methods[(string)$rate->getCode()] = (string)__('%1 (%2)', $title ?: $rate->getCode(), $amount);
        }
        return $methods;
    }

    /** @return array<string, string> */
    private function paymentMethods(Quote $quote): array
    {
        $methods = [];
        foreach ($this->methodList->getAvailableMethods($quote) as $method) {
            $code = $method->getCode();
            if (in_array($code, self::METHODS, true) && $this->zeroTotal->isApplicable($method, $quote)) {
                $methods[$code] = (string)$method->getTitle();
            }
        }
        return $methods;
    }

    private function importPayment(Quote $quote, Address $address, string $code): bool
    {
        $payment = $quote->getPayment();
        // Unsaved quotes do not bind the payment returned by the collection.
        $payment->setQuote($quote);
        $previousData = $payment->getData();
        $address->setPaymentMethod($code);
        $quote->setTotalsCollectedFlag(false);
        try {
            $payment->importData([
                'method' => $code,
                'checks' => [
                    AbstractMethod::CHECK_USE_CHECKOUT,
                    AbstractMethod::CHECK_USE_FOR_COUNTRY,
                    AbstractMethod::CHECK_USE_FOR_CURRENCY,
                    AbstractMethod::CHECK_ORDER_TOTAL_MIN_MAX,
                ],
            ]);
            $instance = $payment->getMethodInstance();
            if ($payment->getMethod() === $code
                && $instance->getCode() === $code
                && $this->zeroTotal->isApplicable($instance, $quote)
            ) {
                return true;
            }
        } catch (LocalizedException) {
            // A store restriction or native payment validation can reject the candidate during import.
        }

        $payment->setData($previousData);
        $address->setPaymentMethod(null);
        $this->collectTotals($quote);
        return false;
    }

    private function choose(mixed $requested, array $available, bool $strict): string
    {
        if (is_string($requested) && isset($available[$requested])) {
            return $requested;
        }
        return $strict ? '' : (string)array_key_first($available);
    }

    private function unavailable(array $result, Phrase $message, bool $strict): array
    {
        if ($strict) {
            throw new LocalizedException($message);
        }
        $result['notice'] = (string)$message;
        return $result;
    }
}
