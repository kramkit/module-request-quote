<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Margin\Approval;
use KramKit\RequestQuote\Model\Margin\Calculator;
use KramKit\RequestQuote\Model\Margin\CatalogCosts;
use KramKit\RequestQuote\Model\Margin\Guard;
use KramKit\RequestQuote\Model\OfferCalculator;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarginApprovalTest extends TestCase
{
    private const REQUEST = ['request_id' => 9, 'version' => 3, 'store_id' => 1, 'currency' => 'EUR'];
    private const ITEMS = [['item_id' => 4, 'qty' => '3'], ['item_id' => 8, 'qty' => '2']];
    private const PRICES = [4 => '9', 8 => '70'];
    private const REASON = 'Pilot pricing for Zürich';
    private int $admin = 12;
    private bool $override = true;
    private bool $view = true;
    private bool $enabled = true;
    private string $floor = '20';
    private array $costs = [4 => '8', 8 => '52'];
    private array $submitted = [];
    private array $audit = [];
    private Approval $approval;
    private Guard $guard;

    protected function setUp(): void
    {
        $db = $this->createStub(AdapterInterface::class);
        $select = $this->createStub(Select::class);
        foreach (['from', 'forUpdate', 'where'] as $name) {
            $select->method($name)->willReturnSelf();
        }
        $db->method('select')->willReturn($select);
        $db->method('fetchRow')->willReturnCallback(fn () =>
            ($this->submitted['decision'] ?? '') === 'pending' ? $this->submitted : false);
        $db->method('insert')->willReturnCallback(function (string $table, array $row): int {
            if ($table === 'kramkit_rfq_approval') {
                $this->submitted = $row + ['decision' => 'pending'];
            } else {
                self::assertSame('kramkit_rfq_margin_exception', $table);
                $this->audit[] = $row;
            }
            return 1;
        });
        $db->method('update')->willReturnCallback(function (string $table, array $changes, array $where): int {
            self::assertSame('kramkit_rfq_approval', $table);
            self::assertSame([
                'request_id = ?' => 9,
                'request_version = ?' => 3,
                'draft_revision = ?' => 6,
                'decision = ?' => 'pending',
            ], $where);
            $this->submitted = $changes + $this->submitted;
            return 1;
        });
        $requests = $this->createStub(Requests::class);
        $requests->method('connection')->willReturn($db);
        $requests->method('table')->willReturnArgument(0);
        $requests->method('items')->willReturn(self::ITEMS);
        $access = $this->createStub(Access::class);
        $access->method('seller')->willReturnCallback(fn () => $this->admin);
        $config = $this->createStub(Config::class);
        $config->method('marginEnabled')->willReturn(true);
        $config->method('independentApproval')->willReturnCallback(fn () => $this->enabled);
        $config->method('checkoutEnabled')->willReturn(true);
        $config->method('minimumGrossMargin')->willReturnCallback(fn () => $this->floor);
        $costs = $this->createStub(CatalogCosts::class);
        $costs->method('forRequest')->willReturnCallback(function ($row, $items, bool $lock) {
            self::assertTrue($lock);
            return $this->costs;
        });
        $auth = $this->createStub(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturnCallback(fn ($resource) => match ($resource) {
            'KramKit_RequestQuote::view_margin' => $this->view,
            'KramKit_RequestQuote::override_margin' => $this->override,
            default => true,
        });
        $calculator = new OfferCalculator();
        $this->guard = new Guard($config, $auth, $requests, $costs, new Calculator(), $calculator);
        $this->approval = new Approval($requests, $this->guard, $access, $config, $calculator);
    }

    private function submit(array $prices = self::PRICES, string $reason = self::REASON): void
    {
        $this->approval->submitLocked(self::REQUEST, self::ITEMS, [
            'prices' => $prices,
            'message' => " Terms\r\nIncluded ",
            'days' => '14',
        ], 6, 12, $reason);
    }

    public function testDecisionUsesOnlyTheSubmittedTermsAndRecordsBothPeople(): void
    {
        $this->override = false;
        $this->submit();
        self::assertSame(12, $this->submitted['submitted_by']);
        self::assertSame([], $this->audit);
        $this->admin = 17;
        $this->override = true;
        $result = $this->approval->decideLocked(self::REQUEST, 6, 17, 'approve', 'For this contract');
        self::assertSame('167.0000', $result['offer']['subtotal']);
        self::assertSame("Terms\nIncluded", $result['message']);
        self::assertSame(14, $result['days']);
        self::assertSame('approved', $this->submitted['decision']);
        self::assertSame(17, $this->submitted['decided_by']);
        self::assertSame('For this contract', $this->submitted['decision_note']);
        self::assertSame(4, $this->audit[0]['version']);
        self::assertSame(17, $this->audit[0]['admin_id']);
        self::assertSame(self::REASON, $this->audit[0]['reason']);
        self::assertSame($this->submitted['snapshot'], $this->audit[0]['snapshot']);
        $this->expectExceptionMessage('no longer pending');
        $this->approval->decideLocked(self::REQUEST, 6, 17, 'approve', '');
    }

    public function testRejectionReturnsNoOfferAndPreservesTheReason(): void
    {
        $this->submit();
        $this->admin = 21;
        self::assertNull($this->approval->decideLocked(self::REQUEST, 6, 21, 'reject', 'Price too low'));
        self::assertSame('rejected', $this->submitted['decision']);
        self::assertSame('Price too low', $this->submitted['decision_note']);
        self::assertSame([], $this->audit);
    }

    public static function blockedDecisions(): array
    {
        return [
            ['self', 'approve'], ['self', 'reject'], ['unauthorized', 'approve'], ['forged', 'approve'],
            ['disabled', 'approve'], ['cost', 'approve'], ['floor', 'approve'], ['price', 'approve'],
            ['missing', 'approve'], ['no note', 'reject'], ['unknown', 'publish'],
        ];
    }

    #[DataProvider('blockedDecisions')]
    public function testBlockedDecisionsLeavePendingTermsIntact(string $case, string $decision): void
    {
        $this->submit();
        $this->admin = $case === 'self' ? 12 : 23;
        $this->override = $case !== 'unauthorized';
        $this->enabled = $case !== 'disabled';
        if ($case === 'cost') {
            $this->costs[4] = '8.001';
        } elseif ($case === 'floor') {
            $this->floor = '21';
        } elseif ($case === 'price') {
            $this->submitted['proposal'] = str_replace('167.0000', '166.0000', $this->submitted['proposal']);
        } elseif ($case === 'missing') {
            $this->costs = [];
        }
        try {
            $this->approval->decideLocked(self::REQUEST, 6, $case === 'forged' ? 24 : $this->admin, $decision, '');
            self::fail('An invalid decision was accepted.');
        } catch (LocalizedException) {
            self::assertSame('pending', $this->submitted['decision']);
            self::assertSame([], $this->audit);
        }
    }

    public function testOverridePermissionAloneCannotBypassTheSecondPerson(): void
    {
        $offer = (new OfferCalculator())->calculate(self::ITEMS, self::PRICES);
        $this->expectExceptionMessage('independent review');
        $this->guard->assertOffer(self::REQUEST, self::ITEMS, $offer, 12, self::REASON);
    }

    public function testHiddenCostsBlockSubmissionAndHistory(): void
    {
        $this->view = false;
        self::assertSame([], $this->approval->history(self::REQUEST));
        $this->expectExceptionMessage('unavailable');
        $this->submit();
    }

    public function testPassingPricesDoNotCreateExceptions(): void
    {
        $this->expectExceptionMessage('meet the margin requirement');
        $this->submit([4 => '10', 8 => '70']);
    }

    public function testWhitespaceDoesNotExplainAnException(): void
    {
        $this->expectExceptionMessage('private reason');
        $this->submit(self::PRICES, " \n\u{200B}");
    }
}
