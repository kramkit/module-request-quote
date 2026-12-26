<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Reminder\Queue;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReminderQueueTest extends TestCase
{
    #[DataProvider('history')]
    public function testDiscoveryConsumesTheRevisionWithoutOverwritingDeliveryHistory(int|false $existing): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('update')->with('kramkit_rfq', ['reminder_pending' => 0], [
            'request_id = ?' => 21, 'version = ?' => 3, 'reminder_pending = ?' => 1,
        ])->willReturn(1);
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $db->method('select')->willReturn($select);
        $db->method('fetchOne')->willReturn($existing);
        $db->expects($existing === false ? self::once() : self::never())->method('insert')
            ->with('kramkit_rfq_reminder', [
                'request_id' => 21, 'version' => 3, 'kind' => 'buyer', 'status' => 'sending',
                'attempts' => 0, 'next_at' => null,
            ]);
        $requests = $this->createMock(Requests::class);
        $requests->method('table')->willReturnArgument(0);
        $requests->expects(self::once())->method('transaction')->willReturnCallback(
            static fn (callable $operation): bool => $operation($db)
        );

        self::assertSame($existing === false, (new Queue($requests))->reserveNew(21, 3, 'buyer'));
    }

    public static function history(): array
    {
        return ['new revision' => [false], 'recorded revision' => [21]];
    }
}
