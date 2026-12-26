<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\CounterDraft;
use KramKit\RequestQuote\Model\CounterLines;
use Magento\Customer\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CounterLinesTest extends TestCase
{
    private const ITEMS = [['item_id' => '17'], ['item_id' => 23]];
    private const REQUEST = ['request_id' => 1, 'version' => 3, 'status' => 'offered'];

    public function testFormOnlyIncludesTouchedRowsAndKeepsPrecision(): void
    {
        $lines = CounterLines::fromForm([
            17 => ['unit_price' => '  ', 'note' => ''],
            23 => ['unit_price' => ' 001.2 ', 'note' => " Zürich\r\n東京 "],
        ]);
        self::assertCount(1, $lines);
        self::assertSame(
            [23 => ['unit_price' => '1.2000', 'note' => "Zürich\n東京"]],
            CounterLines::validate($lines, self::ITEMS)
        );
        self::assertSame([], CounterLines::validate([], self::ITEMS));
    }

    public function testFullQuoteAcceptsInternationalCommentsWithoutChangingPrices(): void
    {
        $lines = array_fill(1, 100, ['note' => str_repeat('市', 500)]);
        $lines[31] = ['unit_price' => '0.0001'];
        $items = array_map(static fn(int $id) => ['item_id' => $id], range(1, 100));
        $result = CounterLines::validate(CounterLines::fromForm($lines), $items);
        self::assertCount(100, $result);
        self::assertNull($result[1]['unit_price']);
        self::assertSame('0.0001', $result[31]['unit_price']);
        self::assertNull($result[31]['note']);
        self::assertSame(500, mb_strlen($result[100]['note']));
    }

    #[DataProvider('badFeedback')]
    public function testRejectsInvalidLinesAsAWhole(array $input): void
    {
        $this->expectException(LocalizedException::class);
        CounterLines::validate($input, self::ITEMS);
    }

    public static function badFeedback(): iterable
    {
        $valid = ['item_id' => 17, 'note' => 'Ask'];
        yield 'duplicate item' => [[$valid, $valid]];
        yield 'other request' => [[$valid, ['item_id' => 18, 'note' => 'Ask']]];
        yield 'unaddressed' => [[['note' => 'Ask']]];
        yield 'empty feedback' => [[['item_id' => 23, 'note' => " \u{200B}"]]];
        yield 'unknown keys' => [[$valid + ['cost' => '10']]];
        yield 'too many' => [array_fill(0, 101, $valid)];
        yield 'non-list' => [[7 => $valid]];
        yield 'non-integer id' => [[['item_id' => '17', 'note' => 'Ask']]];
        foreach (['-1', '0', '0.00001', '99,00', '1e2', '999999999.00', '1.0USD', 1.5, []] as $index => $price) {
            yield 'invalid price ' . $index => [[$valid + ['unit_price' => $price]]];
        }
        foreach ([str_repeat('é', 501), "\0", "\xFF", [], 4] as $index => $note) {
            yield 'invalid note ' . $index => [[['item_id' => 17, 'note' => $note]]];
        }
    }

    #[DataProvider('invalidForms')]
    public function testRejectsUnexpectedFormData(mixed $data): void
    {
        $this->expectException(LocalizedException::class);
        CounterLines::fromForm($data);
    }

    public static function invalidForms(): array
    {
        return [['17'], [[17 => 'line']], [[17 => ['item_id' => 23]]], [array_fill(0, 101, [])]];
    }

    public function testDraftIsSingleUseAndBoundToSubjectAndOffer(): void
    {
        $sessionId = 'one';
        $customerId = 5;
        $data = [];
        $session = $this->createStub(Session::class);
        $session->method('getSessionId')->willReturnCallback(static function () use (&$sessionId) {
            return $sessionId;
        });
        $session->method('getCustomerId')->willReturnCallback(static function () use (&$customerId) {
            return $customerId;
        });
        $session->method('getData')->willReturnCallback(static function ($key) use (&$data) {
            return $data[$key] ?? null;
        });
        $session->method('__call')->willReturnCallback(static function ($method, $args) use (&$data, $session) {
            if ($method === 'setData') {
                $data[$args[0]] = $args[1];
            } elseif ($method === 'unsetData') {
                unset($data[$args[0]]);
            }
            return $session;
        });
        $draft = new CounterDraft($session);
        $remember = static fn() => $draft->remember(1, 3, 'Proposal', [17 => [
            'unit_price' => '9,20', 'note' => 'Shipping?', 'unexpected' => 'unused',
        ]]);
        $remember();
        self::assertSame([], $draft->take(['request_id' => 2] + self::REQUEST));
        self::assertSame(
            ['message' => 'Proposal', 'lines' => [17 => ['unit_price' => '9,20', 'note' => 'Shipping?']]],
            $draft->take(self::REQUEST)
        );
        self::assertSame([], $draft->take(self::REQUEST));
        $remember();
        $sessionId = 'two';
        self::assertSame([], $draft->take(self::REQUEST));
        $remember();
        $customerId++;
        self::assertSame([], $draft->take(self::REQUEST));
        $remember();
        self::assertSame([], $draft->take(['status' => 'expired'] + self::REQUEST));
        $remember();
        self::assertSame([], $draft->take(['version' => 4] + self::REQUEST));
        $remember();
        $data[array_key_first($data)]['expires'] = time() - 1;
        self::assertSame([], $draft->take(self::REQUEST));
    }
}
