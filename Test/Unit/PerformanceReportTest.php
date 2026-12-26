<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Reminder\Settings;
use KramKit\RequestQuote\Model\Reporting\Performance;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Platform\Quote as SqlQuote;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

final class PerformanceReportTest extends TestCase
{
    private array $queries = [];

    public function testSummaryAggregatesOnlyAfterEventRollupAndKeepsRefundAmountsInTheOrderCurrency(): void
    {
        $summaryRow = [
            'store_id' => 6, 'origin' => 'guest', 'currency' => 'EUR', 'requests' => '3', 'orders' => '2',
            'amount' => '1000.1375', 'canceled_orders' => '1', 'kept_orders' => '1', 'kept_amount' => '380.0825',
            'net_paid' => '326.0043', 'open_offer_value' => '0.0000', 'pending_payments' => '0', 'payment_reviews' => '1',
        ];
        $report = $this->fixture($summaryRow)->report(30);
        self::assertSame(['since', 'rows', 'waiting', 'expiring'], array_keys($report));
        self::assertSame([$summaryRow + ['conversion' => '66.7%']], $report['rows']);
        self::assertCount(3, $this->queries);

        $summary = $this->queries[0];
        $from = $summary->getPart(Select::FROM);
        self::assertSame(['q', 'o', 'p'], array_keys($from));
        self::assertSame('o.entity_id = q.order_id AND o.store_id = q.store_id', $from['o']['joinCondition']);
        self::assertSame('p.order_id = o.entity_id AND p.store_id = q.store_id', $from['p']['joinCondition']);
        self::assertSame(['q.store_id', 'q.currency', 'q.origin'], $summary->getPart(Select::GROUP));
        $rollup = $from['q']['tableName'];
        self::assertInstanceOf(Select::class, $rollup);
        self::assertSame(['r.request_id'], $rollup->getPart(Select::GROUP));
        self::assertSame(['r', 'e', 'n'], array_keys($rollup->getPart(Select::FROM)));
        self::assertStringContainsString(
            "r.created_at >= '" . $report['since'] . "'",
            implode(' ', $rollup->getPart(Select::WHERE))
        );

        $sql = $summary->assemble();
        self::assertStringContainsString('COUNT(q.order_id) AS `orders`', $sql);
        self::assertStringContainsString("COUNT(CASE WHEN o.state = 'canceled' THEN 1 END) AS `canceled_orders`", $sql);
        self::assertStringContainsString("COUNT(CASE WHEN o.state <> 'canceled' THEN 1 END) AS `kept_orders`", $sql);
        self::assertStringContainsString("WHEN o.state <> 'canceled' THEN COALESCE(q.subtotal, 0)", $sql);
        self::assertStringContainsString("WHEN o.state <> 'canceled' AND o.order_currency_code = q.currency", $sql);
        self::assertStringContainsString('COALESCE(o.total_paid, 0) - COALESCE(o.total_refunded, 0)', $sql);
        self::assertMatchesRegularExpression("/q.status = 'offered' AND q.expires_at > '[^']+'/", $sql);
        self::assertStringContainsString("p.status IN ('pending', 'open', 'checking')", $sql);
        self::assertStringContainsString("p.order_id IS NULL AND o.state = 'pending_payment'", $sql);
        self::assertStringContainsString("WHEN o.state <> 'canceled' AND p.status = 'review'", $sql);

        self::assertSame(20, $this->queries[1]->getPart(Select::LIMIT_COUNT));
        self::assertSame(20, $this->queries[2]->getPart(Select::LIMIT_COUNT));
    }

    public function testReplyMetricsMeasureElapsedTimeAndKeepIncompleteTurnsOutOfCompletedReplyCounts(): void
    {
        $this->fixture(['orders' => 0, 'requests' => 0])->report(7);
        $summary = $this->queries[0];
        $rollup = $summary->getPart(Select::FROM)['q']['tableName'];
        $sql = $rollup->assemble();
        self::assertStringContainsString(
            "n.request_id = IF(e.actor_type = 'buyer' AND e.action = 'counter', e.request_id, NULL) AND n.version = e.version + 1",
            $sql
        );
        self::assertStringContainsString(
            "MIN(CASE WHEN r.origin <> 'sales' AND e.actor_type = 'seller' AND e.action IN ('offer', 'decline')"
            . ' THEN e.created_at END) AS `first_reply`',
            $sql
        );
        self::assertStringContainsString('TIMESTAMPDIFF(SECOND, e.created_at, n.created_at)', $sql);
        self::assertStringContainsString(
            'n.created_at <= TIMESTAMPADD(HOUR, CASE r.store_id WHEN 6 THEN 12 ELSE 24 END, e.created_at)',
            $sql
        );
        self::assertStringContainsString("n.version IS NULL AND r.status = 'countered' AND e.version = r.version", $sql);
        self::assertStringContainsString("n.actor_type = 'buyer' AND n.action = 'cancel' THEN 1 END)", $sql);
        self::assertStringNotContainsString('actor_id', $sql);
        self::assertStringNotContainsString('message', $sql);

        $sql = $summary->assemble();
        self::assertStringContainsString('SUM(q.counter_seconds) / NULLIF(SUM(q.counter_replies), 0) / 60', $sql);
        self::assertStringContainsString('q.first_reply <= TIMESTAMPADD(HOUR, q.reply_hours, q.created_at)', $sql);
        self::assertStringContainsString("q.first_reply IS NULL AND q.status = 'submitted'", $sql);
        self::assertStringContainsString("q.first_reply IS NULL AND q.status = 'cancelled'", $sql);
    }

    public function testUnsupportedWindowDoesNotQuery(): void
    {
        $this->expectException(LocalizedException::class);
        try {
            $this->fixture([])->report(14);
        } finally {
            self::assertSame([], $this->queries);
        }
    }

    private function fixture(array $row): Performance
    {
        $db = $this->createStub(Mysql::class);
        $sqlQuote = new SqlQuote();
        $renderer = new SelectRenderer([
            ['part' => Select::COLUMNS, 'sort' => 200, 'renderer' => new Select\ColumnsRenderer($sqlQuote)],
            ['part' => Select::FROM, 'sort' => 400, 'renderer' => new Select\FromRenderer($sqlQuote)],
            ['part' => Select::WHERE, 'sort' => 500, 'renderer' => new Select\WhereRenderer()],
            ['part' => Select::GROUP, 'sort' => 600, 'renderer' => new Select\GroupRenderer($sqlQuote)],
            ['part' => Select::ORDER, 'sort' => 800, 'renderer' => new Select\OrderRenderer($sqlQuote)],
        ]);
        $db->method('select')->willReturnCallback(static fn () => new Select($db, $renderer));
        $db->method('quoteInto')->willReturnCallback(static function (string $condition, string|array $value): string {
            return str_replace('?', "'" . implode("', '", (array)$value) . "'", $condition);
        });
        $db->method('fetchAll')->willReturnCallback(function (Select $select) use ($row): array {
            $this->queries[] = $select;
            return count($this->queries) === 1 ? [$row] : [];
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        $access = $this->createStub(Access::class);
        $access->method('seller')->willReturn(18);
        $reminders = $this->createStub(Settings::class);
        $reminders->method('hours')->willReturnMap([[0, 'sales', 24], [6, 'sales', 12], [7, 'sales', 24]]);
        $stores = $this->createStub(StoreManagerInterface::class);
        $custom = $this->createStub(StoreInterface::class);
        $custom->method('getId')->willReturn(6);
        $default = $this->createStub(StoreInterface::class);
        $default->method('getId')->willReturn(7);
        $stores->method('getStores')->willReturn([$custom, $default]);
        return new Performance($access, new Requests($resource), $reminders, $stores);
    }
}
