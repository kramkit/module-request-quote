<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Checkout;

use KramKit\RequestQuote\Model\Basket\Eligibility;
use KramKit\RequestQuote\Model\Query;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;

class CartBuilder
{
    public function __construct(
        private readonly Query $query,
        private readonly Requests $requests,
        private readonly Offer $offer,
        private readonly QuoteFactory $quotes,
        private readonly StoreManagerInterface $stores,
        private readonly CustomerRepositoryInterface $customers,
        private readonly TaxConfig $tax,
        private readonly Lines $lines,
        private readonly Options $options,
        private readonly Totals $totals,
        private readonly Eligibility $eligibility,
        private readonly \KramKit\RequestQuote\Model\Payment\Settings $cards
    ) {
    }

    /** @return array{0:Quote, 1:array} A new unpersisted cart and public checkout review. */
    public function build(int $id, int $version, array $choices, bool $strict): array
    {
        $request = $this->query->getForBuyer($id);
        if (!$request['checkout_enabled']) {
            throw new LocalizedException(__('Order conversion is unavailable for this store.'));
        }
        $this->offer->verify($request, $version);
        $this->eligibility->assertAllowed(
            array_column($request['items'], 'product_id'),
            (int)$request['store_id'],
            (int)$request['customer_id']
        );
        $store = $this->stores->getStore((int)$request['store_id']);
        $currency = $request['currency'];
        if ($currency !== $store->getCurrentCurrencyCode() || $currency !== $store->getBaseCurrencyCode()) {
            throw new LocalizedException(__('This offer must be in the current store base currency to place an order.'));
        }
        if ($this->tax->priceIncludesTax($store)) {
            throw new LocalizedException(__('Offer checkout requires catalog prices that exclude tax. Contact the seller.'));
        }
        $customer = $this->customers->getById((int)$request['customer_id']);
        $quote = $this->quotes->create();
        $quote->setStore($store);
        $quote->setCustomer($customer);
        $quote->setCustomerIsGuest(false);
        $quote->setIsActive(false);
        $quote->setIsMultiShipping(false);
        $quote->setBaseCurrencyCode($currency);
        $quote->setStoreCurrencyCode($currency);
        $quote->setQuoteCurrencyCode($currency);
        $quote->setBaseToQuoteRate(1);
        $quote->setData('kramkit_rfq_id', $id);
        $quote->setData('kramkit_rfq_allow_card', $this->cards->enabled((int)$request['store_id']));

        $selections = array_column($this->requests->items($id), 'selection', 'item_id');
        $items = $request['items'];
        foreach ($items as &$line) {
            $line['selection'] = $selections[$line['item_id']] ?? null;
        }
        unset($line);
        $this->lines->add($quote, $items);
        $review = $this->options->apply($quote, $choices, $strict);
        $review['request'] = $request;
        $review['token'] = '';
        $review['totals'] = [];
        if ($review['notice'] === '') {
            $review['totals'] = $this->totals->quote($quote, $request);
            if (!$quote->validateMinimumAmount()) {
                throw new LocalizedException(__('The order does not meet the store minimum. Contact the seller.'));
            }
        } elseif ($strict) {
            throw new LocalizedException(__('Please review delivery and payment before placing this order.'));
        }
        return [$quote, $review];
    }

    /** Include contact details and the exact terms that accompanied the selected rates. */
    public function terms(Quote $quote, array $review): array
    {
        $fields = [
            'customer_address_id', 'prefix', 'firstname', 'middlename', 'lastname', 'suffix', 'company',
            'street', 'postcode', 'city', 'country_id', 'region', 'region_id', 'telephone', 'fax', 'vat_id',
        ];
        $addresses = [$quote->getBillingAddress()];
        if (!$quote->isVirtual()) {
            $addresses[] = $quote->getShippingAddress();
        }
        $contact = [];
        foreach ($addresses as $address) {
            $contact[] = array_map(static fn(string $key) => $address->getData($key), $fields);
        }
        $request = $review['request'];
        $choices = $review['choices'];
        return [
            (int)$request['request_id'], (int)$request['version'], (int)$request['store_id'],
            (int)$request['customer_id'], (int)$quote->getCustomerGroupId(), $quote->getCustomerEmail(),
            $request['currency'], $request['expires_at'], $request['items'], $choices, $contact,
            $review['payment_methods'][$choices['payment_method']],
            $review['shipping_methods'][$choices['shipping_method']] ?? null,
            $review['totals'], $review['agreements'],
            $choices['payment_method'] === \KramKit\RequestQuote\Model\Payment\Method::CODE
                ? hash('sha256', $this->cards->key((int)$request['store_id'])) : null,
        ];
    }
}
