<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Controller\Request\View;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\CounterDraft;
use KramKit\RequestQuote\Model\Payment\Hosted;
use KramKit\RequestQuote\Model\Query;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\NotFoundException;
use Magento\Framework\Phrase;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Result\Page;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HostedReturnTest extends TestCase
{
    #[DataProvider('states')]
    public function testReturnOnlyRefreshesAnUnsettledLocalState(
        ?string $state,
        mixed $step,
        bool $waiting,
        ?int $delay
    ): void {
        $query = $this->createMock(Query::class);
        $query->expects(self::once())->method('getForBuyer')->with(27)->willReturn(['order_id' => 92]);
        $hosted = $this->createMock(Hosted::class);
        $hosted->expects(self::once())->method('buyerState')->with(27)->willReturn($state);
        $hosted->expects(self::never())->method('redirectForBuyer');
        $hosted->expects(self::never())->method('refresh');
        $url = $this->createMock(UrlInterface::class);
        $page = $this->createMock(Page::class);
        if ($delay !== null) {
            $url->expects(self::once())->method('getUrl')->with('requestquote/request/view', [
                'id' => 27, '_secure' => true, '_nosid' => true, '_query' => ['rfq_return' => (int)$step + 1],
            ])->willReturn('https://store.example.test/next');
            $page->expects(self::once())->method('setHeader')->with(
                'Refresh', $delay . '; url=https://store.example.test/next', true
            );
        } else {
            $url->expects(self::never())->method('getUrl');
            $page->expects(self::never())->method('setHeader');
        }
        $action = $this->action($query, $hosted, $url, $step);
        $action->expects(self::once())->method('page')->with(
            self::isInstanceOf(Phrase::class),
            self::callback(static fn (array $data): bool => $data['payment_state'] === $state
                && $data['payment_return_pending'] === $waiting)
        )->willReturn($page);
        self::assertSame($page, $action->execute());
    }

    public static function states(): array
    {
        return [
            'first response' => ['open', '1', true, 2],
            'webhook still running' => ['checking', '2', true, 4],
            'stop after two' => ['pending', '3', true, null],
            'paid' => ['paid', '1', false, null],
            'expired' => ['expired', '1', false, null],
            'seller review' => ['review', '1', false, null],
            'offline' => [null, '1', false, null],
            'cancel or ordinary visit' => ['open', null, false, null],
            'invalid marker' => ['open', 'paid', false, null],
            'malformed marker' => ['open', ['1'], false, null],
        ];
    }

    public function testUnownedRequestCannotReadPaymentOnReturn(): void
    {
        $query = $this->createStub(Query::class);
        $query->method('getForBuyer')->willThrowException(new NoSuchEntityException());
        $hosted = $this->createMock(Hosted::class);
        $hosted->expects(self::never())->method('buyerState');
        $action = $this->action($query, $hosted, $this->createStub(UrlInterface::class), '1');
        $action->expects(self::never())->method('page');
        $this->expectException(NotFoundException::class);
        $action->execute();
    }

    private function action(Query $query, Hosted $hosted, UrlInterface $url, mixed $step): View
    {
        $request = $this->createStub(Http::class);
        $request->method('getParam')->willReturnCallback(static fn ($key) => $key === 'id' ? '27' : $step);
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getUrl')->willReturn($url);
        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $customer = $this->createStub(Session::class);
        $customer->method('authenticate')->willReturn(true);
        return $this->getMockBuilder(View::class)->setConstructorArgs([
            $context, $config, $customer, $query, $hosted, $this->createStub(CounterDraft::class),
        ])->onlyMethods(['page'])->getMock();
    }
}
