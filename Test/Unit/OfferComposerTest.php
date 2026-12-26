<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Admin\OfferComposer;
use KramKit\RequestQuote\Model\Admin\SalesOffer;
use KramKit\RequestQuote\Model\Basket\Import;
use KramKit\RequestQuote\Model\Config;
use Magento\Backend\Model\Auth\Session as AuthSession;
use Magento\Backend\Model\Session;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Magento\User\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OfferComposerTest extends TestCase
{
    private const FIELDS = [
        'store_id' => '2', 'email' => 'buyer@example.test', 'lines' => "A,1,12\nB,3,20",
        'days' => '14', 'message' => 'Rabat • Zürich',
    ];

    private int $adminId = 41;

    private function composer(SalesOffer $offer, ?ComposerSession $session = null): OfferComposer
    {
        $access = $this->createStub(Access::class);
        $access->method('initiator')->willReturnCallback(fn(): int => $this->adminId);
        return new OfferComposer($session ?? new ComposerSession(), $access, $offer);
    }

    public function testConfirmationPublishesOnlyReviewedFieldsOnce(): void
    {
        $offer = $this->createMock(SalesOffer::class);
        $preview = ['buyer' => ['customer_id' => 11]];
        $offer->expects(self::once())->method('preview')->with(self::FIELDS)->willReturn($preview);
        $composer = $this->composer($offer);
        $composer->preview([
            'email' => ' buyer@example.test ', 'lines' => "A,1,12\r\nB,3,20",
            'customer_id' => '700', 'preview_token' => 'untrusted', 'unit_price' => '1',
        ] + self::FIELDS);
        $token = $composer->current()['token'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $token);
        $offer->expects(self::once())->method('publish')->with(self::FIELDS, $preview, $token)->willReturn(38);
        self::assertSame(38, $composer->confirm('publish', $token));
        self::assertSame([], $composer->current());
        $this->expectException(LocalizedException::class);
        $composer->confirm('publish', $token);
    }

    public function testEditingRetainsInputAndInvalidatesTheOldPreview(): void
    {
        $offer = $this->createMock(SalesOffer::class);
        $offer->expects(self::never())->method('publish');
        $composer = $this->composer($offer);
        $composer->preview(self::FIELDS);
        $first = $composer->current()['token'];
        self::assertNull($composer->confirm('edit', $first));
        self::assertSame(self::FIELDS, $composer->current()['fields']);
        self::assertArrayNotHasKey('preview', $composer->current());
        $composer->preview(['days' => '5'] + self::FIELDS);
        self::assertNotSame($first, $composer->current()['token']);
        $this->expectException(LocalizedException::class);
        $composer->confirm('publish', $first);
    }

    public function testOtherAdministratorAndExpiredSessionCannotRetrievePreview(): void
    {
        $session = new ComposerSession();
        $composer = $this->composer($this->createStub(SalesOffer::class), $session);
        $composer->preview(self::FIELDS);
        $session->value['until'] = time() - 1;
        self::assertSame([], $composer->current());
        self::assertNull($session->value);
        $composer->preview(self::FIELDS);
        $this->adminId++;
        self::assertSame([], $composer->current());
        self::assertNull($session->value);
    }

    public function testFailedPublicationRequiresNewReview(): void
    {
        $offer = $this->createMock(SalesOffer::class);
        $offer->expects(self::once())->method('publish')->willThrowException(new LocalizedException(__('Changed')));
        $composer = $this->composer($offer);
        $composer->preview(self::FIELDS);
        try {
            $composer->confirm('publish', $composer->current()['token']);
            self::fail('Expected publication to stop.');
        } catch (LocalizedException) {
            self::assertArrayNotHasKey('token', $composer->current());
            self::assertSame(self::FIELDS, $composer->current()['fields']);
        }
    }

    public static function invalidFields(): iterable
    {
        yield [['store_id' => '0']];
        yield [['store_id' => '1abc']];
        yield [['days' => '91']];
        yield [['days' => '-1']];
        yield [['days' => '1.5']];
        yield [['days' => ['14']]];
        yield [['email' => 'unregistered']];
        yield [['message' => str_repeat('é', 2001)]];
        yield [['lines' => str_repeat('a', 131073)]];
        yield [['message' => "X\x00Y"]];
        yield [['lines' => "\x80"]];
    }

    #[DataProvider('invalidFields')]
    public function testInvalidInputIsRejectedBeforeAccountLookup(array $input): void
    {
        $offer = $this->createMock(SalesOffer::class);
        $offer->expects(self::never())->method('preview');
        $this->expectException(LocalizedException::class);
        $this->composer($offer)->preview($input + self::FIELDS);
    }

    public static function incompletePrices(): iterable
    {
        yield ['ABC'];
        yield ['ABC,,15'];
        yield ['ABC,3,0'];
        yield ['ABC,1,'];
        yield ['ABC,1,-10'];
        yield ['ABC,1,1.23456'];
    }

    #[DataProvider('incompletePrices')]
    public function testSellerMustProvideQuantityAndPrice(string $row): void
    {
        $this->expectException(LocalizedException::class);
        (new Import())->parse($row, true);
    }

    public static function requiredPermissions(): iterable
    {
        foreach (['KramKit_RequestQuote::view', 'KramKit_RequestQuote::manage',
            'KramKit_RequestQuote::initiate', 'Magento_Customer::manage'] as $permission) {
            yield [$permission];
        }
    }

    #[DataProvider('requiredPermissions')]
    public function testEveryPermissionIsRequired(string $missing): void
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(17);
        $admin = new class ($user) extends AuthSession {
            public function __construct(private readonly User $seller)
            {
            }

            public function isLoggedIn()
            {
                return true;
            }

            public function getUser(): User
            {
                return $this->seller;
            }
        };
        $acl = $this->createStub(AuthorizationInterface::class);
        $acl->method('isAllowed')->willReturnCallback(static fn($id) => $id !== $missing);
        $access = new Access(
            $this->createStub(CustomerSession::class),
            $admin,
            $acl,
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(Config::class)
        );
        $this->expectException(AuthorizationException::class);
        $access->initiator();
    }
}

class ComposerSession extends Session
{
    public ?array $value = null;

    public function __construct()
    {
    }

    public function getData($key = '', $clear = false)
    {
        return $this->value;
    }

    public function setData($key, $value = null)
    {
        $this->value = $value;
        return $this;
    }

    public function unsetData($key = null)
    {
        $this->value = null;
        return $this;
    }
}
