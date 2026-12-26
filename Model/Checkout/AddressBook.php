<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Checkout;

use Magento\Customer\Api\Data\AddressInterface;
use Magento\Directory\Model\AllowedCountries;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\AddressFactory;
use Magento\Store\Model\ScopeInterface;

class AddressBook
{
    public function __construct(
        private readonly AddressFactory $addressFactory,
        private readonly AllowedCountries $allowedCountries
    ) {
    }

    /**
     * @return array<int, array{address: Address, label: string}>
     */
    public function getAvailable(Quote $quote): array
    {
        $customerId = (int)$quote->getCustomerId();
        if ($customerId < 1 || $quote->getCustomerIsGuest()) {
            throw new LocalizedException(__('Sign in to choose a saved address for this offer.'));
        }
        $customer = $quote->getCustomer();
        if ((int)$customer->getId() !== $customerId) {
            throw new LocalizedException(__('Sign in to choose a saved address for this offer.'));
        }

        $countries = $this->allowedCountries->getAllowedCountries(ScopeInterface::SCOPE_STORE, $quote->getStoreId());
        $available = [];
        foreach ($customer->getAddresses() ?? [] as $savedAddress) {
            $id = (int)$savedAddress->getId();
            if ($id < 1 || (int)$savedAddress->getCustomerId() !== $customerId
                || !$savedAddress->getCountryId() || !in_array($savedAddress->getCountryId(), $countries, true)
            ) {
                continue;
            }

            $address = $this->addressFactory->create();
            $address->setQuote($quote);
            $address->importCustomerAddressData($savedAddress);
            $address->setCustomerId($customerId);
            $address->setCustomerAddressId($id);
            $address->setCustomerAddressData($savedAddress);
            $address->setStoreId($quote->getStoreId());
            $address->setSaveInAddressBook(0);
            $address->setShouldIgnoreValidation(false);

            if ($address->validate() === true) {
                $available[$id] = ['address' => $address, 'label' => $this->label($savedAddress)];
            }
        }
        return $available;
    }

    private function label(AddressInterface $address): string
    {
        $parts = [
            trim($address->getFirstname() . ' ' . $address->getLastname()),
            (string)$address->getCompany(),
            ...($address->getStreet() ?? []),
            (string)$address->getCity(),
            (string)$address->getRegion()?->getRegion(),
            (string)$address->getPostcode(),
            (string)$address->getCountryId(),
        ];
        return implode(', ', array_filter(array_map('trim', $parts), static fn (string $part) => $part !== ''));
    }
}
