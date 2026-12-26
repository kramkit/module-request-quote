<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Admin\Inbox;
use KramKit\RequestQuote\Model\Reminder\Settings;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Platform\Quote as SqlQuote;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

final class InboxTest extends TestCase
{
    private const NOW = '2031-05-10 12:00:00';

    private array $counts = [];
    private array $detailQueries = [];

    public function testOverdueDeadlinesUseStoreHoursWithoutCheckingEmailSettings(): void
    {
        $inbox = $this->inbox(2, [
            ['status' => 'submitted', 'store_id' => 2, 'updated_at' => '2031-05-10 06:00:00', 'expires_at' => null],
            ['status' => 'countered', 'store_id' => 3, 'updated_at' => '2031-05-08 12:00:00', 'expires_at' => null],
        ]);
        $result = $inbox->page(1, $inbox->normalizeFilters(['queue' => Inbox::OVERDUE], $inbox->storeNames()));
        self::assertSame([self::NOW, self::NOW], array_column($result['rows'], 'reply_due_at'));
        $where = implode(' ', $this->counts[0]->getPart(Select::WHERE));
        self::assertStringContainsString("r.status IN ('submitted', 'countered')", $where);
        self::assertStringContainsString("r.store_id IN (2) AND r.updated_at <= '2031-05-10 06:00:00'", $where);
        self::assertStringContainsString("r.store_id IN (3) AND r.updated_at <= '2031-05-08 12:00:00'", $where);
        $columns = $this->pageQuery()->getPart(Select::COLUMNS);
        self::assertSame('TIMESTAMPADD(HOUR, CASE r.store_id WHEN 2 THEN 6 WHEN 3 THEN 48 END, r.updated_at)', (string)$columns[1][1]);
        self::assertSame([['sort_at', 'ASC'], ['r.request_id', 'ASC']], $this->pageQuery()->getPart(Select::ORDER));
    }

    public function testExpiryBoundsAndPaginationAreAppliedBeforeEnrichment(): void
    {
        $inbox = $this->inbox(100000);
        $filters = $inbox->normalizeFilters([
            'queue' => Inbox::EXPIRING,
            'store_id' => '2',
            'assignment' => 'mine',
        ], $inbox->storeNames());
        $result = $inbox->page(10000, $filters);
        self::assertSame(5000, $result['page_number']);
        self::assertSame(100000, $result['total']);
        self::assertCount(1, $this->counts);
        self::assertCount(1, $this->detailQueries);
        $count = $this->counts[0];
        self::assertSame(['r', 'h'], array_keys($count->getPart(Select::FROM)));
        self::assertSame('COUNT(*)', (string)$count->getPart(Select::COLUMNS)[0][1]);
        self::assertEmpty($count->getPart(Select::ORDER));
        self::assertNull($count->getPart(Select::LIMIT_COUNT));
        $scope = implode(' ', $count->getPart(Select::WHERE));
        self::assertStringContainsString('r.store_id = 2', $scope);
        self::assertStringContainsString('h.owner_id = 18', $scope);
        self::assertStringContainsString("r.status = 'offered'", $scope);
        self::assertStringContainsString("r.expires_at > '2031-05-10 12:00:00'", $scope);
        self::assertStringContainsString("r.expires_at <= '2031-05-12 12:00:00'", $scope);
        $page = $this->pageQuery();
        self::assertSame($count->getPart(Select::WHERE), $page->getPart(Select::WHERE));
        self::assertSame(20, $page->getPart(Select::LIMIT_COUNT));
        self::assertSame(99980, $page->getPart(Select::LIMIT_OFFSET));
        self::assertSame('r.expires_at', (string)$page->getPart(Select::COLUMNS)[1][1]);
        self::assertSame(['q', 'r', 'c', 'g', 'p', 'h', 'owner'], array_keys($this->detailQueries[0]->getPart(Select::FROM)));
        $sql = $this->detailQueries[0]->assemble();
        self::assertStringContainsString('FROM (SELECT `r`.`request_id`, r.expires_at AS `sort_at`', $sql);
        self::assertStringContainsString('LIMIT 20 OFFSET 99980) AS `q`', $sql);
        self::assertStringContainsString('ORDER BY `q`.`sort_at` ASC, `q`.`request_id` ASC', $sql);
    }

    public function testPaymentQueueIsStoreBoundAndPrioritizesReview(): void
    {
        $inbox = $this->inbox(1);
        $filters = $inbox->normalizeFilters(['queue' => Inbox::PAYMENTS], $inbox->storeNames());
        $inbox->page(1, $filters);
        $joins = $this->counts[0]->getPart(Select::FROM);
        self::assertSame(['r', 'p'], array_keys($joins));
        self::assertSame('p.order_id = r.order_id AND p.store_id = r.store_id', $joins['p']['joinCondition']);
        self::assertStringContainsString(
            "p.status IN ('pending', 'open', 'checking', 'review')",
            implode(' ', $this->counts[0]->getPart(Select::WHERE))
        );
        self::assertSame([['sort_rank', 'ASC'], ['sort_at', 'ASC'], ['r.request_id', 'ASC']], $this->pageQuery()->getPart(Select::ORDER));
        self::assertSame("CASE WHEN p.status = 'review' THEN 0 ELSE 1 END", (string)$this->pageQuery()->getPart(Select::COLUMNS)[2][1]);
    }

    public function testBrowseSeeksBothWaysAcrossTiedTimestampsWithoutCounting(): void
    {
        $inbox = $this->inbox(0, batches: [
            $this->rows(range(45, 25)),
            $this->rows(range(25, 5)),
            $this->rows(range(5, 1)),
            $this->rows(range(6, 26)),
            $this->rows(range(26, 45)),
        ]);
        $filters = $inbox->normalizeFilters(['store_id' => '2'], $inbox->storeNames());

        $first = $inbox->browse($filters);
        self::assertSame(20, $first['page_size']);
        self::assertSame(range(45, 26), array_column($first['rows'], 'request_id'));
        self::assertArrayNotHasKey('sort_at', $first['rows'][0]);
        self::assertNull($first['previous_cursor']);
        self::assertNotNull($first['next_cursor']);

        $middle = $inbox->browse($filters, $first['next_cursor']);
        self::assertSame(range(25, 6), array_column($middle['rows'], 'request_id'));
        self::assertNotNull($middle['previous_cursor']);
        self::assertNotNull($middle['next_cursor']);

        $last = $inbox->browse($filters, $middle['next_cursor']);
        self::assertSame(range(5, 1), array_column($last['rows'], 'request_id'));
        self::assertNotNull($last['previous_cursor']);
        self::assertNull($last['next_cursor']);

        self::assertSame($middle, $inbox->browse($filters, $last['previous_cursor']));
        self::assertSame($first, $inbox->browse($filters, $middle['previous_cursor']));
        self::assertCount(0, $this->counts);
        self::assertCount(5, $this->detailQueries);
        foreach (array_keys($this->detailQueries) as $index) {
            self::assertSame(21, $this->pageQuery($index)->getPart(Select::LIMIT_COUNT));
            self::assertNull($this->pageQuery($index)->getPart(Select::LIMIT_OFFSET));
        }
        self::assertSame([['sort_at', 'DESC'], ['r.request_id', 'DESC']], $this->pageQuery(1)->getPart(Select::ORDER));
        self::assertStringContainsString(
            "r.updated_at < '2031-05-10 12:00:00' OR (r.updated_at = '2031-05-10 12:00:00' AND r.request_id < 26)",
            $this->where(1)
        );
        self::assertSame([['sort_at', 'ASC'], ['r.request_id', 'ASC']], $this->pageQuery(3)->getPart(Select::ORDER));
        self::assertSame([['q.sort_at', 'ASC'], ['q.request_id', 'ASC']], $this->detailQueries[3]->getPart(Select::ORDER));
        self::assertStringContainsString(
            "r.updated_at > '2031-05-10 12:00:00' OR (r.updated_at = '2031-05-10 12:00:00' AND r.request_id > 5)",
            $this->where(3)
        );
        self::assertStringContainsString('r.store_id = 2', $this->where(3));
    }

    public function testBrowseSeeksAcrossPaymentRanksInBothDirections(): void
    {
        $review = $this->rows(range(1, 20), 0);
        $other = $this->rows(range(21, 40), 1);
        $inbox = $this->inbox(0, batches: [
            [...$review, $other[0]], $other, array_reverse($review),
        ]);
        $filters = $inbox->normalizeFilters(['queue' => Inbox::PAYMENTS], $inbox->storeNames());
        $first = $inbox->browse($filters);
        $last = $inbox->browse($filters, $first['next_cursor']);
        self::assertSame(range(21, 40), array_column($last['rows'], 'request_id'));
        self::assertArrayNotHasKey('sort_rank', $last['rows'][0]);
        self::assertNull($last['next_cursor']);
        self::assertSame($first, $inbox->browse($filters, $last['previous_cursor']));

        $rank = "CASE WHEN p.status = 'review' THEN 0 ELSE 1 END";
        self::assertStringContainsString("$rank > 0 OR ($rank = 0 AND (p.updated_at >", $this->where(1));
        self::assertStringContainsString("$rank < 1 OR ($rank = 1 AND (p.updated_at <", $this->where(2));
        self::assertSame(
            [['sort_rank', 'DESC'], ['sort_at', 'DESC'], ['r.request_id', 'DESC']],
            $this->pageQuery(2)->getPart(Select::ORDER)
        );
        self::assertSame([], $this->counts);
    }

    public function testBrowseRestartsForInvalidMismatchedOrEmptySavedPositions(): void
    {
        $firstRows = $this->rows(range(21, 1));
        $inbox = $this->inbox(0, batches: [$firstRows, $firstRows, $firstRows, [], $firstRows]);
        $filters = $inbox->normalizeFilters([], $inbox->storeNames());
        $first = $inbox->browse($filters);
        $cursor = $first['next_cursor'];

        $invalidDate = str_replace('2031-05-10', '2031-02-31', $cursor);
        self::assertSame($first, $inbox->browse($filters, $invalidDate));
        self::assertSame('', $this->where(1));

        $changedFilters = $inbox->normalizeFilters(['status' => 'accepted'], $inbox->storeNames());
        $changed = $inbox->browse($changedFilters, $cursor);
        self::assertNull($changed['previous_cursor']);
        self::assertSame("(r.status = 'accepted')", $this->where(2));

        self::assertSame($first, $inbox->browse($filters, $cursor));
        self::assertStringContainsString('r.request_id < 2', $this->where(3));
        self::assertSame('', $this->where(4));
        self::assertSame([], $this->counts);
    }

    public function testExistingFiltersAndExplicitSortArePreserved(): void
    {
        $inbox = $this->inbox(1, [
            ['status' => 'offered', 'store_id' => 2, 'updated_at' => '2031-05-09 06:00:00', 'expires_at' => self::NOW],
        ]);
        $filters = $inbox->normalizeFilters([
            'store_id' => '400', 'request_id' => '42', 'status' => 'expired', 'assignment' => 'unassigned',
            'sort' => Inbox::OLDEST, 'queue' => ['overdue'],
        ], $inbox->storeNames());
        self::assertSame('', $filters['queue']);
        self::assertSame(0, $filters['store_id']);
        $result = $inbox->page(1, $filters);
        self::assertSame('expired', $result['rows'][0]['status']);
        self::assertNull($result['rows'][0]['reply_due_at']);
        $where = implode(' ', $this->counts[0]->getPart(Select::WHERE));
        self::assertStringContainsString('r.request_id = 42', $where);
        self::assertStringContainsString("r.expires_at IS NULL OR r.expires_at <= '2031-05-10 12:00:00'", $where);
        self::assertStringContainsString('h.owner_id IS NULL', $where);
        self::assertSame([['sort_at', 'ASC'], ['r.request_id', 'ASC']], $this->pageQuery()->getPart(Select::ORDER));
    }

    public function testAnEmptyPageSkipsEnrichment(): void
    {
        $inbox = $this->inbox(0);
        $result = $inbox->page(999, $inbox->normalizeFilters([], []));
        self::assertSame(['rows' => [], 'total' => 0, 'page_size' => 20, 'page_number' => 1], $result);
        self::assertSame(['r'], array_keys($this->counts[0]->getPart(Select::FROM)));
        self::assertSame([], $this->detailQueries);
    }

    public function testInaccessibleInboxDoesNotRunAQuery(): void
    {
        $inbox = $this->inbox(0, authorized: false);
        $this->expectException(AuthorizationException::class);
        try {
            $inbox->browse($inbox->normalizeFilters([], []));
        } finally {
            self::assertSame([], $this->counts);
            self::assertSame([], $this->detailQueries);
        }
    }

    public function testReviewQueueSelectsCurrentDraftOnlyInAuthorizedStores(): void
    {
        $inbox = $this->inbox(1, approvalStores: [2]);
        $stores = $inbox->storeNames();
        self::assertTrue($inbox->hasApprovalQueue($stores));
        $inbox->page(1, $inbox->normalizeFilters(['queue' => Inbox::APPROVALS], $stores));
        $query = $this->pageQuery();
        $from = $query->getPart(Select::FROM);
        self::assertStringContainsString('d.request_version = r.version', $from['d']['joinCondition']);
        self::assertStringContainsString('a.draft_revision = d.revision', $from['a']['joinCondition']);
        $where = implode(' ', $query->getPart(Select::WHERE));
        self::assertStringContainsString("a.decision = 'pending'", $where);
        self::assertStringContainsString('r.store_id IN (2)', $where);
        self::assertSame('a.submitted_at', (string)$query->getPart(Select::COLUMNS)[1][1]);
        self::assertSame([['sort_at', 'ASC'], ['r.request_id', 'ASC']], $query->getPart(Select::ORDER));
    }

    public function testReviewQueueHidesCountsForStaffWithoutMarginAccess(): void
    {
        $inbox = $this->inbox(0);
        $stores = $inbox->storeNames();
        self::assertFalse($inbox->hasApprovalQueue($stores));
        $inbox->page(1, $inbox->normalizeFilters(['queue' => Inbox::APPROVALS], $stores));
        self::assertStringContainsString('1 = 0', implode(' ', $this->counts[0]->getPart(Select::WHERE)));
    }

    private function pageQuery(int $index = 0): Select
    {
        $page = $this->detailQueries[$index]->getPart(Select::FROM)['q']['tableName'];
        self::assertInstanceOf(Select::class, $page);
        return $page;
    }

    private function where(int $index): string
    {
        return implode(' ', $this->pageQuery($index)->getPart(Select::WHERE));
    }

    private function rows(array $ids, ?int $rank = null): array
    {
        return array_map(static fn (int $id): array => [
            'request_id' => $id,
            'status' => 'accepted',
            'store_id' => 2,
            'updated_at' => self::NOW,
            'expires_at' => null,
            'sort_at' => self::NOW,
            'sort_rank' => $rank,
        ], $ids);
    }

    private function inbox(
        int $total,
        array $rows = [],
        bool $authorized = true,
        array $approvalStores = [],
        array $batches = []
    ): Inbox {
        $db = $this->createStub(Mysql::class);
        $sqlQuote = new SqlQuote();
        $renderer = new SelectRenderer([
            ['part' => Select::COLUMNS, 'sort' => 200, 'renderer' => new Select\ColumnsRenderer($sqlQuote)],
            ['part' => Select::FROM, 'sort' => 400, 'renderer' => new Select\FromRenderer($sqlQuote)],
            ['part' => Select::WHERE, 'sort' => 500, 'renderer' => new Select\WhereRenderer()],
            ['part' => Select::ORDER, 'sort' => 800, 'renderer' => new Select\OrderRenderer($sqlQuote)],
            ['part' => Select::LIMIT_COUNT, 'sort' => 900, 'renderer' => new Select\LimitRenderer()],
        ]);
        $db->method('select')->willReturnCallback(static fn () => new Select($db, $renderer));
        $db->method('quoteInto')->willReturnCallback(static function (string $condition, int|string|array $value): string {
            $literals = array_map(static fn ($item) => is_int($item) ? (string)$item : "'$item'", (array)$value);
            return str_replace('?', implode(', ', $literals), $condition);
        });
        $db->method('fetchOne')->willReturnCallback(function (Select $select) use ($total): int {
            $this->counts[] = $select;
            return $total;
        });
        $db->method('fetchAll')->willReturnCallback(function (Select $select) use ($rows, $batches): array {
            $this->detailQueries[] = $select;
            return $batches[array_key_last($this->detailQueries)] ?? $rows;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);

        $access = $this->createStub(Access::class);
        $access->method('approvalStores')->willReturn($approvalStores);
        $access->method('seller')->willReturnCallback(static function (bool $manage) use ($authorized): int {
            self::assertFalse($manage);
            if (!$authorized) {
                throw new AuthorizationException(__('Access denied.'));
            }
            return 18;
        });

        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([$this->store(2), $this->store(3)]);
        $reminders = $this->createStub(Settings::class);
        $reminders->method('enabled')->willThrowException(new \LogicException('Email settings must not be read.'));
        $reminders->method('hours')->willReturnMap([[2, 'sales', 6], [3, 'sales', 48]]);
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(strtotime(self::NOW . ' UTC'));
        return new Inbox(new Requests($resource), $access, $reminders, $stores, $clock);
    }

    private function store(int $id): Store
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn($id);
        $store->method('getName')->willReturn('Store ' . $id);
        $store->method('getCode')->willReturn('store_' . $id);
        return $store;
    }
}
