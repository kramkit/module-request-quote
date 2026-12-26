<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

final class RequestTransactionTest extends TestCase
{
    public function testUnwindsNestedSavesWithoutRollingBackTheCallerOnError(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::exactly(4))->method('getTransactionLevel')->willReturn(1, 3, 2, 1);
        $db->expects(self::once())->method('beginTransaction');
        $db->expects(self::exactly(2))->method('rollBack');
        $db->expects(self::never())->method('commit');
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $this->expectException(\TypeError::class);
        (new Requests($resource))->transaction(static function () {
            throw new \TypeError('Nested persistence failure');
        });
    }
}
