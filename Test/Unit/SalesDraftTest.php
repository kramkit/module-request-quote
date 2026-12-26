<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Admin\Draft;
use KramKit\RequestQuote\Model\Admin\MarginPricePreview;
use KramKit\RequestQuote\Model\Admin\ProposalDraft;
use KramKit\RequestQuote\Model\Admin\ProposalPricing;
use KramKit\RequestQuote\Model\Admin\ReplyTemplates;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Query;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Backend\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

final class SalesDraftTest extends TestCase
{
    private const REQUEST = [
        'request_id' => 19,
        'store_id' => 2,
        'version' => 3,
        'status' => 'submitted',
        'expires_at' => null,
    ];
    private const FIELDS = ['prices' => [41 => '7.00', 42 => ''], 'days' => '', 'message' => '価格 – bonjour'];

    private ?array $stored = null;

    private function fixture(int $adminId = 9, bool $enabled = true): ProposalDraft
    {
        $db = $this->createStub(AdapterInterface::class);
        $select = $this->createStub(Select::class);
        $select->method('where')->willReturnSelf();
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('forUpdate')->willReturnSelf();
        $db->method('select')->willReturn($select);
        $db->method('fetchRow')->willReturnCallback(fn () => $this->stored ?? false);
        $db->method('insertOnDuplicate')->willReturnCallback(function (string $table, array $row): int {
            self::assertSame('kramkit_rfq_draft', $table);
            $this->stored = $row + ['username' => 'staff' . $row['admin_id']];
            return 1;
        });

        $requests = $this->createStub(Requests::class);
        $requests->method('connection')->willReturn($db);
        $requests->method('transaction')->willReturnCallback(static fn ($operation) => $operation($db));
        $requests->method('select')->willReturn($select);
        $requests->method('get')->willReturn(self::REQUEST);
        $requests->method('table')->willReturnArgument(0);
        $requests->method('items')->willReturn([
            ['item_id' => 41, 'target_price' => '6.50'],
            ['item_id' => 42, 'target_price' => null],
        ]);

        $access = $this->createStub(Access::class);
        if ($adminId > 0) {
            $access->method('seller')->willReturn($adminId);
        } else {
            $access->method('seller')->willThrowException(new AuthorizationException(__('Permission denied.')));
        }
        if (!$enabled) {
            $access->method('requireEnabled')->willThrowException(new LocalizedException(__('Store disabled.')));
        }

        $config = $this->createStub(Config::class);
        $config->method('checkoutEnabled')->willReturn(true);
        $query = $this->createStub(Query::class);
        $query->method('getForAdmin')->willReturn(self::REQUEST + ['items' => [
            ['item_id' => 41, 'target_price' => '6.50'],
            ['item_id' => 42, 'counter_price' => '12.00'],
        ]]);
        $marginPrices = $this->createStub(MarginPricePreview::class);
        $marginPrices->method('prices')->willReturn([41 => '8.00', 42 => '9.00']);
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap([
            ['kramkit_requestquote/sales_reply/template_1', 'store', 2, 'Thank you for your request.'],
        ]);
        return new ProposalDraft(
            $requests,
            $access,
            $config,
            new ProposalPricing(),
            $query,
            $marginPrices,
            new ReplyTemplates($scopeConfig),
            $this->createStub(\KramKit\RequestQuote\Model\Margin\Approval::class)
        );
    }

    public function testPreviewChangesOnlyTheReturnedFormFields(): void
    {
        $drafts = $this->fixture();
        $copy = $drafts->apply(19, 3, 0, 'copy_targets', self::FIELDS);
        self::assertSame([41 => '6.50', 42 => ''], $copy['prices']);
        self::assertSame(self::FIELDS['prices'], $copy['before_preview']);
        $adjustment = $drafts->apply(19, 3, 0, 'adjust_prices', self::FIELDS + ['percent' => '10']);
        self::assertSame([41 => '7.70', 42 => ''], $adjustment['prices']);
        self::assertSame(self::FIELDS['message'], $adjustment['message']);
        self::assertNull($this->stored);
    }

    public function testCounterMarginAndTemplatePreviewsKeepTheSavedDraftIntact(): void
    {
        $drafts = $this->fixture();
        $drafts->apply(19, 3, 0, 'save_draft', self::FIELDS);
        $saved = $this->stored;
        $counter = $drafts->apply(19, 3, 1, 'copy_counter_prices', self::FIELDS);
        self::assertSame([41 => '7.00', 42 => '12.00'], $counter['prices']);
        self::assertSame(self::FIELDS['prices'], $counter['before_preview']);
        $margin = $drafts->apply(19, 3, 1, 'apply_margin_floor', self::FIELDS);
        self::assertSame([41 => '8.00', 42 => '9.00'], $margin['prices']);
        self::assertSame(self::FIELDS['prices'], $margin['before_preview']);
        self::assertTrue($margin['margin_adjusted']);
        $reply = $drafts->apply(19, 3, 1, 'preview_reply_template', self::FIELDS + [
            'reply_template' => '1',
            'append_reply_template' => '1',
        ]);
        self::assertSame(array_replace(self::FIELDS, [
            'message' => self::FIELDS['message'] . "\n\nThank you for your request.",
        ]), $reply);
        self::assertSame($saved, $this->stored);
    }

    public function testDraftCanBeResumedByAnotherAdminAndDiscardDoesNotReuseItsRevision(): void
    {
        $firstAdmin = $this->fixture();
        $secondAdmin = $this->fixture(10);
        self::assertSame([], $firstAdmin->apply(19, 3, 0, 'save_draft', self::FIELDS));
        $resumed = $secondAdmin->load(self::REQUEST);
        self::assertSame(1, $resumed['revision']);
        self::assertSame(self::FIELDS, array_intersect_key($resumed['proposal'], self::FIELDS));
        self::assertSame(9, $resumed['proposal']['admin_id']);
        self::assertSame('staff9', $resumed['proposal']['username']);
        self::assertMatchesRegularExpression('/^[0-9-]{10} [0-9:]{8}$/', $resumed['proposal']['updated_at']);

        $secondAdmin->apply(19, 3, 1, 'discard_draft', []);
        self::assertSame('null', $this->stored['payload']);
        self::assertSame(['revision' => 2, 'proposal' => null], $firstAdmin->load(self::REQUEST));
        $secondAdmin->apply(19, 3, 2, 'save_draft', self::FIELDS);
        self::assertSame(3, $firstAdmin->load(self::REQUEST)['revision']);
        self::assertSame(10, $firstAdmin->load(self::REQUEST)['proposal']['admin_id']);

        $this->expectExceptionMessage('The staff draft has changed.');
        $firstAdmin->apply(19, 3, 1, 'save_draft', self::FIELDS);
    }

    public function testRejectsWorkOnAStaleQuoteRevision(): void
    {
        $this->expectExceptionMessage('This request has changed.');
        $this->fixture()->apply(19, 2, 0, 'copy_targets', self::FIELDS);
    }

    public function testTemporaryRecoveryCannotOverwriteTheCurrentDraftFieldsAfterAConcurrentSave(): void
    {
        $access = $this->createStub(Access::class);
        $access->method('seller')->willReturn(9);
        $request = self::REQUEST + ['items' => [['item_id' => 41]]];
        $query = $this->createStub(Query::class);
        $query->method('getForAdmin')->willReturn($request);
        $session = new class extends Session {
            private array $values = [];

            public function __construct()
            {
            }

            public function getData($key = '', $clear = false)
            {
                return $this->values[$key] ?? null;
            }

            public function setData($key, $value = null)
            {
                $this->values[$key] = $value;
                return $this;
            }

            public function unsetData($key = null)
            {
                unset($this->values[$key]);
                return $this;
            }
        };
        $recovery = new Draft($session, $access, $query);

        $recovery->save(19, 3, 'offer', 'Try this price', [41 => '2.00001'], '14', ['draft_revision' => 0]);
        self::assertSame([41 => '2.00001'], $recovery->consume($request, 0)['prices']);
        $recovery->save(19, 3, 'offer', 'Try this price', [41 => '2.00001'], '14', ['draft_revision' => 0]);
        self::assertSame([], $recovery->consume($request, 1));
        self::assertSame([], $recovery->consume($request, 0));
    }

    public function testDisabledStoreCannotReadOrDiscardTheDraft(): void
    {
        $this->fixture()->apply(19, 3, 0, 'save_draft', self::FIELDS);
        $drafts = $this->fixture(10, false);
        self::assertSame(['revision' => 0, 'proposal' => null], $drafts->load(self::REQUEST));
        $this->expectExceptionMessage('Store disabled.');
        $drafts->apply(19, 3, 1, 'discard_draft', []);
    }

    public function testAdminWithoutManageCannotReadOrSaveTheDraft(): void
    {
        $this->fixture()->apply(19, 3, 0, 'save_draft', self::FIELDS);
        $drafts = $this->fixture(0);
        self::assertSame(['revision' => 0, 'proposal' => null], $drafts->load(self::REQUEST));
        $this->expectException(AuthorizationException::class);
        $drafts->apply(19, 3, 1, 'save_draft', self::FIELDS);
    }
}
