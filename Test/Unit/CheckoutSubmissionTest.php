<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Checkout\CartBuilder;
use KramKit\RequestQuote\Model\Checkout\Checkout;
use KramKit\RequestQuote\Model\Checkout\Confirmation;
use KramKit\RequestQuote\Model\Checkout\Inventory;
use KramKit\RequestQuote\Model\Checkout\Options;
use KramKit\RequestQuote\Model\Checkout\Placement;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Payment\Gateway;
use KramKit\RequestQuote\Model\Payment\Hosted;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckoutSubmissionTest extends TestCase
{
    private const TOKEN = '0000000000000000000000000000000000000000000000000000000000000123';
    private const SCOPE = ['store_id' => 3, 'customer_id' => 10];
    private const REQUEST_ID = 12;

    public function testCommittedOrderReplayUsesOnlyTheScopedLink(): void
    {
        [$requests, $inventory, $confirmation, $checkout] = $this->checkout([$this->orderLink()]);
        $requests->expects(self::never())->method('transaction');
        $requests->expects(self::never())->method('items');
        $inventory->expects(self::never())->method('protect');
        $confirmation->expects(self::never())->method('assertCurrent');

        self::assertSame(45, $checkout->place(self::REQUEST_ID, 1, [], self::TOKEN, []));
    }

    public function testRejectsAWellFormedUnknownTokenBeforeInventoryWork(): void
    {
        $unplaced = ['order_id' => null];
        [$requests, $inventory, $confirmation, $checkout] = $this->checkout([$unplaced, $unplaced]);
        $requests->expects(self::never())->method('transaction');
        $requests->expects(self::never())->method('items');
        $inventory->expects(self::never())->method('protect');
        $error = new LocalizedException(__('Review your totals and confirm again.'));
        $confirmation->expects(self::once())->method('assertCurrent')->with(self::TOKEN)->willThrowException($error);
        $this->expectExceptionObject($error);

        $checkout->place(self::REQUEST_ID, 1, [], self::TOKEN, []);
    }

    #[DataProvider('inventoryOutcomes')]
    public function testConcurrentSameTokenRetryReturnsExistingOrder(bool $inventoryUnavailable): void
    {
        [$requests, $inventory, $confirmation, $checkout, $locked] = $this->checkout([
            ['order_id' => null], $this->orderLink(),
        ]);
        $locked->expects($inventoryUnavailable ? self::never() : self::once())->method('forUpdate')->with(true);
        $requests->expects(self::once())->method('items')->with(self::REQUEST_ID)->willReturn([]);
        $requests->expects($inventoryUnavailable ? self::never() : self::once())->method('transaction')->willReturnCallback(
            fn (callable $operation): array => $operation($this->createStub(AdapterInterface::class))
        );
        $confirmation->expects(self::once())->method('assertCurrent')->with(self::TOKEN);
        $inventory->expects(self::once())->method('protect')->willReturnCallback(
            static function (int $store, array $items, callable $submit) use ($inventoryUnavailable): array {
                self::assertSame(self::SCOPE['store_id'], $store);
                if ($inventoryUnavailable) {
                    throw new LocalizedException(__('The items are being updated.'));
                }
                return $submit();
            }
        );

        self::assertSame(45, $checkout->place(self::REQUEST_ID, 1, [], self::TOKEN, []));
    }

    public function testConcurrentOrderRequiresTheWinningToken(): void
    {
        [$requests, $inventory, $confirmation, $checkout] = $this->checkout([
            ['order_id' => null], $this->orderLink(str_repeat('a', 64)),
        ]);
        $requests->expects(self::never())->method('transaction');
        $requests->expects(self::once())->method('items')->with(self::REQUEST_ID)->willReturn([]);
        $confirmation->expects(self::once())->method('assertCurrent')->with(self::TOKEN);
        $inventory->expects(self::once())->method('protect')
            ->willThrowException(new LocalizedException(__('The items are being updated.')));
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('An order already exists.');

        $checkout->place(self::REQUEST_ID, 1, [], self::TOKEN, []);
    }

    public static function inventoryOutcomes(): array
    {
        return ['inventory failure' => [true], 'locked request lookup' => [false]];
    }

    private function orderLink(string $token = self::TOKEN): array
    {
        return ['order_id' => '45', 'order_token_hash' => hash('sha256', $token)];
    }

    private function checkout(array $headers): array
    {
        $access = $this->createStub(Access::class);
        $access->method('buyer')->willReturn(self::SCOPE);
        $requests = $this->createMock(Requests::class);
        $select = $this->createMock(Select::class);
        $select->expects(self::exactly(count($headers)))->method('columns')->with('order_token_hash')->willReturnSelf();
        $requests->expects(self::exactly(count($headers)))->method('select')->with(self::SCOPE)->willReturn($select);
        $requests->expects(self::exactly(count($headers)))->method('get')->with($select, self::REQUEST_ID)
            ->willReturnOnConsecutiveCalls(...$headers);
        $builder = $this->createMock(CartBuilder::class);
        $builder->expects(self::never())->method('build');
        $confirmation = $this->createMock(Confirmation::class);
        $inventory = $this->createMock(Inventory::class);
        $placement = $this->createMock(Placement::class);
        $placement->expects(self::never())->method('submit');
        $placement->expects(self::never())->method('afterCommit');
        $hosted = $this->createMock(Hosted::class);
        $hosted->expects(self::never())->method('register');

        $checkout = new Checkout(
            $access,
            $this->createStub(Config::class),
            $requests,
            $builder,
            $this->createStub(Options::class),
            $confirmation,
            $inventory,
            $placement,
            $hosted,
            $this->createStub(Gateway::class)
        );
        return [$requests, $inventory, $confirmation, $checkout, $select];
    }
}
