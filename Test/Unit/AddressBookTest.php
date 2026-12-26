<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Checkout\AddressBook;
use Magento\Customer\Api\Data\AddressInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Directory\Model\AllowedCountries;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\AddressFactory;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;

final class AddressBookTest extends TestCase
{
    public function testOffersOnlyOwnedSavedAddressesValidForTheStore(): void
    {
        $quote = $this->quote(false, [
            $this->saved(17, 5, 'FR'),
            $this->saved(23, 5, 'US'),
            $this->saved(29, 12, 'FR'),
            $this->saved(0, 5, 'FR'),
            $this->saved(31, 5, 'FR'),
        ]);
        $countries = $this->createMock(AllowedCountries::class);
        $countries->expects(self::once())->method('getAllowedCountries')
            ->with(ScopeInterface::SCOPE_STORE, 7)->willReturn(['FR' => 'FR']);

        $factory = $this->createMock(AddressFactory::class);
        $validAddress = $this->quoteAddress(true);
        $incompleteAddress = $this->quoteAddress(['The postcode is required.']);
        $factory->expects(self::exactly(2))->method('create')->willReturn($validAddress, $incompleteAddress);

        $available = (new AddressBook($factory, $countries))->getAvailable($quote);

        self::assertSame([17], array_keys($available));
        self::assertSame($validAddress, $available[17]['address']);
        self::assertSame('Jade André, 6 Rue de la Paix, Paris, 75002, FR', $available[17]['label']);
        self::assertSame(17, $validAddress->getCustomerAddressId());
        self::assertSame(5, $validAddress->getCustomerId());
        self::assertSame(7, $validAddress->getStoreId());
        self::assertSame(0, $validAddress->getSaveInAddressBook());
    }

    public function testRejectsGuestQuotesBeforeLookingUpAddresses(): void
    {
        $factory = $this->createMock(AddressFactory::class);
        $factory->expects(self::never())->method('create');
        $this->expectException(LocalizedException::class);

        (new AddressBook($factory, $this->createStub(AllowedCountries::class)))->getAvailable($this->quote(true, []));
    }

    private function quote(bool $guest, array $addresses): Quote
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn(5);
        $customer->method('getAddresses')->willReturn($addresses);
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['getCustomer', 'getStoreId'])->getMock();
        $quote->expects($guest ? self::never() : self::once())->method('getCustomer')->willReturn($customer);
        $quote->method('getStoreId')->willReturn(7);
        $quote->setCustomerId(5);
        $quote->setCustomerIsGuest($guest);
        return $quote;
    }

    private function saved(int $id, int $customerId, string $country): AddressInterface
    {
        $address = $this->createStub(AddressInterface::class);
        $address->method('getId')->willReturn($id);
        $address->method('getCustomerId')->willReturn($customerId);
        $address->method('getCountryId')->willReturn($country);
        $address->method('getFirstname')->willReturn('Jade');
        $address->method('getLastname')->willReturn('André');
        $address->method('getStreet')->willReturn(['6 Rue de la Paix']);
        $address->method('getCity')->willReturn('Paris');
        $address->method('getPostcode')->willReturn('75002');
        return $address;
    }

    private function quoteAddress(array|bool $validationResult): Address
    {
        $address = $this->getMockBuilder(Address::class)->disableOriginalConstructor()
            ->onlyMethods(['setQuote', 'importCustomerAddressData', 'validate'])->getMock();
        $address->expects(self::once())->method('validate')->willReturn($validationResult);
        return $address;
    }
}
