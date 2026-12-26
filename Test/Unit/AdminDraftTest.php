<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Admin\Draft;
use KramKit\RequestQuote\Model\Query;
use Magento\Backend\Model\Session;
use PHPUnit\Framework\TestCase;

final class AdminDraftTest extends TestCase
{
    private function fixture(): array
    {
        $session = new DraftTestSession();
        $access = $this->createMock(Access::class);
        $access->method('seller')->with(true)->willReturn(7);
        $query = $this->createMock(Query::class);
        $request = [
            'request_id' => 12, 'version' => 3, 'store_id' => 2, 'status' => 'submitted',
            'items' => [['item_id' => 21], ['item_id' => 22]]
        ];
        $query->method('getForAdmin')->with(12)->willReturn($request);
        return [new Draft($session, $access, $query), $session, $access, $request];
    }

    public function testOfferDraftIsScopedAndConsumedOnce(): void
    {
        [$draft, , , $request] = $this->fixture();
        $draft->save(12, 3, 'offer', 'Hello & welcome', [21 => '1.00001', 22 => '2', 99 => '9'], '14');
        self::assertSame([
            'action' => 'offer', 'message' => 'Hello & welcome', 'days' => '14',
            'prices' => [21 => '1.00001', 22 => '2']
        ], $draft->consume($request));
        self::assertSame([], $draft->consume($request));
    }

    public function testDeclineDraftDoesNotIncludeOfferFields(): void
    {
        [$draft, , , $request] = $this->fixture();
        $draft->save(12, 3, 'decline', 'Reason', [21 => '1'], '14');
        self::assertSame(['action' => 'decline', 'message' => 'Reason'], $draft->consume($request));
    }

    public function testStaleVersionAndUnavailableActionsAreNotSaved(): void
    {
        [$draft, , , $request] = $this->fixture();
        $draft->save(12, 2, 'offer', 'Stale', [], '14');
        self::assertSame([], $draft->consume($request));
        $draft->save(12, 3, 'unknown', 'Invalid', [], '14');
        self::assertSame([], $draft->consume($request));
        $draft->save(12, 3, 'offer', 'Old', [], '14');
        $request['version'] = 4;
        self::assertSame([], $draft->consume($request));
    }

    public function testOtherRequestDoesNotConsumeDraft(): void
    {
        [$draft, , , $request] = $this->fixture();
        $draft->save(12, 3, 'decline', 'Reason', [], null);
        self::assertSame([], $draft->consume(['request_id' => 13] + $request));
        self::assertSame(['action' => 'decline', 'message' => 'Reason'], $draft->consume($request));
    }

    public function testUnsafeFieldsAreDiscarded(): void
    {
        [$draft, , , $request] = $this->fixture();
        $draft->save(12, 3, 'offer', str_repeat('x', 2001), [21 => ['x'], 22 => '<script>'], ['14']);
        self::assertSame([
            'action' => 'offer', 'message' => null, 'days' => null, 'prices' => []
        ], $draft->consume($request));
    }

    public function testDisabledStoreCannotSaveOrRestore(): void
    {
        [$draft, , $access, $request] = $this->fixture();
        $draft->save(12, 3, 'offer', 'Message', [21 => '1'], '14');
        $access->method('requireEnabled')->willThrowException(new \RuntimeException('Disabled'));
        self::assertSame([], $draft->consume($request));
        $draft->save(12, 3, 'offer', 'Message', [21 => '1'], '14');
        self::assertSame([], $draft->consume($request));
    }

    public function testUnauthorizedAdminCannotSaveOrRestore(): void
    {
        [$draft, $session, , $request] = $this->fixture();
        $draft->save(12, 3, 'offer', 'Message', [21 => '1'], '14');
        $access = $this->createStub(Access::class);
        $access->method('seller')->willThrowException(new \RuntimeException('Unauthorized'));
        $blocked = new Draft($session, $access, $this->createStub(Query::class));
        self::assertSame([], $blocked->consume($request));
        $blocked->save(12, 3, 'offer', 'Message', [21 => '1'], '14');
        self::assertSame([], $draft->consume($request));
    }

    public function testDifferentAdminCannotRestore(): void
    {
        [$draft, $session, , $request] = $this->fixture();
        $draft->save(12, 3, 'offer', 'Message', [21 => '1'], '14');
        $data = $session->getData('kramkit_requestquote_review_draft');
        $data['admin_id'] = 8;
        $session->setData('kramkit_requestquote_review_draft', $data);
        self::assertSame([], $draft->consume($request));
    }
}

class DraftTestSession extends Session
{
    private array $values = [];

    public function __construct()
    {
    }

    public function getData($key = '', $clear = false)
    {
        $value = $this->values[$key] ?? null;
        if ($clear) {
            unset($this->values[$key]);
        }
        return $value;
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
}
