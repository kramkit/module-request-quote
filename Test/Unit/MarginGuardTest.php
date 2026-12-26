<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Margin\Calculator;
use KramKit\RequestQuote\Model\Margin\CatalogCosts;
use KramKit\RequestQuote\Model\Margin\Guard;
use KramKit\RequestQuote\Model\OfferCalculator;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class MarginGuardTest extends TestCase
{
    private const REQUEST = ['request_id' => 21, 'store_id' => 2, 'version' => 3, 'currency' => 'EUR'];
    private const ITEMS = [['item_id' => 10, 'qty' => '1'], ['item_id' => 11, 'qty' => '1']];
    private const PRICES = [10 => '3', 11 => '5'];
    private const PERMISSIONS = ['view', 'manage', 'view_margin', 'override_margin'];

    public function testUnderFloorLineCannotBeHiddenInHealthyAggregate(): void
    {
        $guard = $this->guard([10 => '2.400001', 11 => '1'], ['view', 'manage', 'view_margin']);
        $preview = $guard->preview(self::REQUEST, self::PRICES);
        self::assertTrue($preview['items'][10]['below_floor']);
        self::assertFalse($preview['total']['below_floor']);
        self::assertTrue($preview['below_floor']);
        $this->expectExceptionMessage('The offer is below the minimum gross margin.');
        $this->publish($guard, 'A posted reason cannot grant permission.');
    }

    public function testExactFloorPublishesWithoutException(): void
    {
        $this->publish($this->guard([10 => '2.4', 11 => '4']));
        $this->addToAssertionCount(1);
    }

    public function testMissingCostBlocksEvenAnAuthorizedException(): void
    {
        $guard = $this->guard([10 => '1'], self::PERMISSIONS);
        $this->expectExceptionMessage('every line has a verifiable catalog cost');
        $this->publish($guard, 'Manager approval');
    }

    public function testRequiresMeaningfulPrivateReason(): void
    {
        $guard = $this->guard([10 => '3', 11 => '4'], self::PERMISSIONS);
        $this->expectExceptionMessage('add a private reason');
        $this->publish($guard, "\n \u{200B}\t");
    }

    public function testRecordsAuthorizedExceptionWithExactCostAndPublishedRevision(): void
    {
        $guard = $this->guard([10 => '3.000001', 11 => '4'], self::PERMISSIONS, true, '20', true);
        $this->publish($guard, '  Reprise du matériel  ');
    }

    public function testPrivatePreviewRequiresViewPermission(): void
    {
        $guard = $this->guard([], ['view', 'manage', 'override_margin']);
        self::assertNull($guard->preview(self::REQUEST, self::PRICES));
        self::assertSame([], $guard->history(self::REQUEST));
        self::assertFalse($guard->canOverride(2));
    }

    public function testDisabledStoreSkipsMarginAndInvalidConfigurationFailsClosed(): void
    {
        $this->publish($this->guard([], self::PERMISSIONS, false, 'NaN'));
        $this->expectExceptionMessage('Configure a minimum gross margin');
        $this->publish($this->guard([10 => '1', 11 => '1'], self::PERMISSIONS, true, '100.0001'));
    }

    private function publish(Guard $guard, ?string $reason = null): void
    {
        $offer = (new OfferCalculator())->calculate(self::ITEMS, self::PRICES);
        $guard->assertOffer(self::REQUEST, self::ITEMS, $offer, 7, $reason);
    }

    private function guard(
        array $costValues,
        array $permissions = [],
        bool $enabled = true,
        string $floor = '20',
        bool $expectAudit = false
    ): Guard {
        $config = $this->createStub(Config::class);
        $config->method('marginEnabled')->willReturnCallback(static fn (int $storeId): bool => $storeId === 2 && $enabled);
        $config->method('minimumGrossMargin')->willReturn($floor);
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(static fn (string $resource): bool =>
            in_array(str_replace('KramKit_RequestQuote::', '', $resource), $permissions, true));
        $costs = $this->createStub(CatalogCosts::class);
        $costs->method('forRequest')->willReturn($costValues);
        $requests = $this->createStub(Requests::class);
        $requests->method('items')->willReturn(self::ITEMS);
        $requests->method('table')->willReturnArgument(0);
        $db = $this->createMock(AdapterInterface::class);
        $expectation = $db->expects($expectAudit ? $this->once() : $this->never())->method('insert');
        if ($expectAudit) {
            $expectation->with('kramkit_rfq_margin_exception', $this->callback(static function (array $row): bool {
                $snapshot = json_decode($row['snapshot'], true, 16, JSON_THROW_ON_ERROR);
                self::assertSame('3.0000010000', $snapshot['items'][10]['cost']);
                self::assertSame('EUR', $snapshot['currency']);
                return $row['request_id'] === 21 && $row['version'] === 4 && $row['admin_id'] === 7
                    && $row['reason'] === 'Reprise du matériel';
            }))->willReturn(1);
        }
        $requests->method('connection')->willReturn($db);
        return new Guard($config, $authorization, $requests, $costs, new Calculator(), new OfferCalculator());
    }
}
