<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Controller\Adminhtml\Health\Index;
use KramKit\RequestQuote\Model\Admin\Health;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Payment\Settings as CardSettings;
use KramKit\RequestQuote\Model\Reminder\Settings as ReminderSettings;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Platform\Quote as SqlQuote;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class AdminHealthTest extends TestCase
{
    public function testSelectedStoreControlsAndLocalPaymentReadinessExcludeSensitiveValues(): void
    {
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('isSetFlag')->willReturnCallback(static fn (string $path, string $type, int $id): bool =>
            $type === ScopeInterface::SCOPE_STORE && $id === 5 && in_array($path, [
                'kramkit_requestquote/general/enabled',
                'kramkit_requestquote/general/guest',
                'kramkit_requestquote/general/notifications',
                'kramkit_requestquote/general/checkout',
                'kramkit_requestquote/margin/enabled',
                'kramkit_requestquote/margin/independent_approval',
                'kramkit_requestquote/reminders/enabled',
                'kramkit_requestquote/stripe/enabled',
                'payment/kramkit_rfq_stripe/active',
                'payment/banktransfer/active',
            ], true));
        $scope->method('getValue')->willReturn('operator@example.test');
        $cards = $this->createMock(CardSettings::class);
        $cards->expects(self::once())->method('enabled')->with(5)->willReturn(true);
        $cards->method('live')->willReturn(false);
        $cards->expects(self::never())->method('key');
        $cards->expects(self::never())->method('signingSecret');
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn('5');
        $store->method('getBaseCurrencyCode')->willReturn('EUR');
        $store->method('getDefaultCurrencyCode')->willReturn('EUR');

        $features = $this->health($scope, $cards)->features($store);
        $rows = [];
        foreach ($features as [$label, $status, $detail]) {
            $rows[(string)$label] = [(string)$status, (string)$detail];
        }
        self::assertSame('On', $rows['Quote requests'][0]);
        self::assertSame('Off', $rows['Product-listing actions'][0]);
        self::assertSame('On', $rows['Verified guest requests'][0]);
        self::assertSame('On', $rows['Convert offers to orders'][0]);
        self::assertSame('Independent approval is required for exceptions.', $rows['Margin controls'][1]);
        self::assertSame('Configured locally', $rows['Email delivery setup'][0]);
        self::assertSame('Test configuration present', $rows['Hosted Stripe'][0]);
        self::assertStringContainsString('Bank Transfer', $rows['Offline payments'][1]);
        self::assertStringNotContainsString('operator@example.test', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    public function testCronFetchesAllBoundedTimestampsInOneQuery(): void
    {
        $db = $this->createMock(Mysql::class);
        $quote = new SqlQuote();
        $renderer = new SelectRenderer([
            ['part' => Select::COLUMNS, 'sort' => 200, 'renderer' => new Select\ColumnsRenderer($quote)],
            ['part' => Select::UNION, 'sort' => 300, 'renderer' => new Select\UnionRenderer()],
            ['part' => Select::FROM, 'sort' => 400, 'renderer' => new Select\FromRenderer($quote)],
            ['part' => Select::WHERE, 'sort' => 500, 'renderer' => new Select\WhereRenderer()],
            ['part' => Select::ORDER, 'sort' => 800, 'renderer' => new Select\OrderRenderer($quote)],
            ['part' => Select::LIMIT_COUNT, 'sort' => 900, 'renderer' => new Select\LimitRenderer()],
        ]);
        $db->method('select')->willReturnCallback(static fn () => new Select($db, $renderer));
        $db->method('quoteInto')->willReturnCallback(
            static fn (string $condition, string $value): string => str_replace('?', "'$value'", $condition)
        );
        $results = [
            'kramkit_requestquote_send_notifications' => ['success' => '2026-10-25 12:55:00'],
            'kramkit_requestquote_send_reminders' => [
                'success' => '2026-10-25 12:54:00', 'error' => '2026-10-25 12:58:00',
            ],
            'kramkit_rfq_guest_verification_cleanup' => ['missed' => '2026-10-25 12:57:00'],
            'kramkit_rfq_reconcile_payments' => ['success' => '2026-10-25 12:39:00'],
        ];
        $db->expects(self::never())->method('fetchOne');
        $db->expects(self::once())->method('fetchAll')->willReturnCallback(
            static function (Select $query) use ($results): array {
                $parts = $query->getPart(Select::UNION);
                self::assertCount(12, $parts);
                $sql = $query->assemble();
                self::assertSame(11, substr_count($sql, 'UNION ALL'));
                self::assertSame(12, substr_count($sql, 'LIMIT 1) AS `latest`'));
                $rows = [];
                $checked = [];
                foreach ($parts as [$part, $operator]) {
                    self::assertSame(Select::SQL_UNION_ALL, $operator);
                    $slice = $part->getPart(Select::FROM)['latest']['tableName'];
                    self::assertSame(['prefix_cron_schedule'], array_keys($slice->getPart(Select::FROM)));
                    self::assertSame(['job_code', 'status', 'scheduled_at'], array_column($slice->getPart(Select::COLUMNS), 1));
                    self::assertSame([['scheduled_at', 'DESC']], $slice->getPart(Select::ORDER));
                    self::assertSame(1, $slice->getPart(Select::LIMIT_COUNT));
                    $where = implode(' ', $slice->getPart(Select::WHERE));
                    self::assertStringContainsString("scheduled_at >= '2026-10-24 13:00:00'", $where);
                    self::assertStringContainsString("scheduled_at <= '2026-10-25 13:00:00'", $where);
                    self::assertSame(1, preg_match("/job_code = '([a-z_]+)'.*status = '(success|error|missed)'/", $where, $matches));
                    [, $job, $status] = $matches;
                    $checked[$job][] = $status;
                    if (isset($results[$job][$status])) {
                        $rows[] = ['job_code' => $job, 'status' => $status, 'scheduled_at' => $results[$job][$status]];
                    }
                }
                self::assertSame(array_fill_keys(array_keys($results), ['success', 'error', 'missed']), $checked);
                return $rows;
            }
        );
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturn('prefix_cron_schedule');

        $rows = $this->health(resource: $resource)->cron();
        self::assertSame(['Recent success', 'Last result failed', 'Last run missed', 'No recent success'],
            array_map('strval', array_column($rows, 1)));
        self::assertSame(['2026-10-25 12:55:00', '2026-10-25 12:54:00', null, '2026-10-25 12:39:00'],
            array_column($rows, 2));
    }

    public function testCronReadFailureDoesNotExposeDatabaseDetails(): void
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willThrowException(new \RuntimeException('database detail'));
        self::assertNull($this->health(resource: $resource)->cron());
    }

    public function testPageRequiresConfigurationAndViewPermissions(): void
    {
        $allowed = [];
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(static function (string $resource) use (&$allowed): bool {
            return in_array($resource, $allowed, true);
        });
        $context = $this->createStub(Context::class);
        $context->method('getAuthorization')->willReturn($authorization);
        $action = new Index($context, $this->createStub(PageFactory::class),
            $this->createStub(StoreManagerInterface::class), $this->health());
        $isAllowed = new ReflectionMethod(Index::class, '_isAllowed');
        $allowed = ['KramKit_RequestQuote::config'];
        self::assertFalse($isAllowed->invoke($action));
        $allowed = ['KramKit_RequestQuote::view'];
        self::assertFalse($isAllowed->invoke($action));
        $allowed = ['KramKit_RequestQuote::config', 'KramKit_RequestQuote::view'];
        self::assertTrue($isAllowed->invoke($action));
    }

    private function health(
        ?ScopeConfigInterface $scope = null,
        ?CardSettings $cards = null,
        ?ResourceConnection $resource = null
    ): Health {
        $scope ??= $this->createStub(ScopeConfigInterface::class);
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(strtotime('2026-10-25 13:00:00 UTC'));
        return new Health($scope, new Config($scope), new ReminderSettings($scope),
            $cards ?? $this->createStub(CardSettings::class),
            $resource ?? $this->createStub(ResourceConnection::class), $clock);
    }
}
