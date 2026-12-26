<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Guest\Challenge;
use KramKit\RequestQuote\Model\Guest\Identity;
use KramKit\RequestQuote\Model\Guest\Verification;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

final class GuestClaimTest extends TestCase
{
    public function testFreshClaimProofMovesOnlyStoreScopedUnclaimedRequests(): void
    {
        $database = $this->createMock(AdapterInterface::class);
        $database->expects(self::once())->method('update')->with(
            'kramkit_rfq',
            self::callback(static fn (array $data): bool => $data['customer_id'] === 13
                && $data['guest_id'] === null
                && (string)$data['submission_key'] === "CONCAT('claimed:', request_id)"),
            ['store_id = ?' => 2, 'guest_id = ?' => 18, 'customer_id IS NULL']
        )->willReturn(3);
        $database->expects(self::never())->method('insertOnDuplicate');
        $claim = $this->verification($database, 'Owner@Example.Test', 3);
        self::assertSame(3, $claim->confirm('00123456', 'fresh-claim'));
    }

    public function testClaimRetainsGuestOptOutOnlyWhenRequestsMove(): void
    {
        foreach ([0, 2] as $moved) {
            $database = $this->createMock(AdapterInterface::class);
            $database->expects(self::once())->method('update')->willReturn($moved);
            $database->expects(self::exactly($moved ? 1 : 0))->method('insertOnDuplicate')->with(
                'kramkit_rfq_reminder_pref',
                ['customer_id' => 13, 'store_id' => 2, 'enabled' => 0],
                ['enabled']
            );
            $claim = $this->verification($database, 'owner@example.test', 3, false);
            self::assertSame($moved, $claim->confirm('00123456', 'fresh-claim'));
        }
    }

    public function testProofForAnOlderAccountEmailCannotClaim(): void
    {
        $database = $this->createMock(AdapterInterface::class);
        $database->expects(self::never())->method('update');
        $claim = $this->verification($database, 'changed@example.test', 3);
        self::assertNull($claim->confirm('00123456', 'fresh-claim'));
    }

    public function testTheSameEmailInAnotherAccountWebsiteCannotClaim(): void
    {
        $database = $this->createMock(AdapterInterface::class);
        $database->expects(self::never())->method('update');
        $claim = $this->verification($database, 'owner@example.test', 9);
        self::assertNull($claim->confirm('00123456', 'fresh-claim'));
    }

    public function testAnOlderPortalFormDoesNotConsumeTheCurrentProof(): void
    {
        $identity = $this->createStub(Identity::class);
        $identity->method('storeId')->willReturn(2);
        $identity->method('customerId')->willReturn(13);
        $identity->method('pending')->willReturn('fresh-claim');
        $challenge = $this->createMock(Challenge::class);
        $challenge->expects(self::never())->method('redeem');

        $verification = new Verification(
            $identity,
            $challenge,
            $this->createStub(Requests::class),
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(Share::class)
        );
        self::assertNull($verification->confirm('00123456', 'old-claim'));
    }

    private function verification(
        AdapterInterface $database,
        string $email,
        int $websiteId,
        bool $reminders = true
    ): Verification {
        $account = $this->createStub(Select::class);
        $account->method('from')->willReturnSelf();
        $account->method('where')->willReturnSelf();
        $account->method('forUpdate')->willReturnSelf();
        $database->method('select')->willReturn($account);
        $database->method('fetchRow')->willReturnOnConsecutiveCalls(
            ['email' => $email, 'website_id' => $websiteId],
            ['guest_id' => 18, 'email' => 'owner@example.test', 'reminders_enabled' => (int)$reminders]
        );

        $identity = $this->createStub(Identity::class);
        $identity->method('storeId')->willReturn(2);
        $identity->method('customerId')->willReturn(13);
        $identity->method('pending')->willReturn('fresh-claim');
        $challenge = $this->createMock(Challenge::class);
        $challenge->expects(self::once())->method('redeem')
            ->with('fresh-claim', 2, 13, '00123456', self::isCallable())
            ->willReturnCallback(static fn (
                string $token,
                int $store,
                int $accountId,
                string $code,
                callable $operation
            ): ?int => $operation($database, 'owner@example.test'));

        $requests = $this->createStub(Requests::class);
        $requests->method('table')->willReturnArgument(0);
        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn(3);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $sharing = $this->createStub(Share::class);
        $sharing->method('isWebsiteScope')->willReturn(true);
        return new Verification($identity, $challenge, $requests, $stores, $sharing);
    }
}
