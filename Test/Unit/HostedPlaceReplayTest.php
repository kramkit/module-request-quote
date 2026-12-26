<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Controller\Request\Place;
use KramKit\RequestQuote\Model\Checkout\Checkout;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Payment\Hosted;
use KramKit\RequestQuote\Model\Workflow;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HostedPlaceReplayTest extends TestCase
{
    #[DataProvider('paymentStates')]
    public function testReplayReturnsToTheQuoteForHostedPayments(?string $state): void
    {
        $request = $this->createStub(Http::class);
        $request->method('getPostValue')->willReturnCallback(static fn($key, $default = null) => match ($key) {
            'id' => '42',
            'version' => '2',
            'token' => 'existing-token',
            default => $default,
        });
        $session = $this->createStub(Session::class);
        $session->method('authenticate')->willReturn(true);
        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $checkout = $this->createMock(Checkout::class);
        $checkout->expects(self::once())->method('place')->willReturn(73);
        $hosted = $this->createMock(Hosted::class);
        $hosted->expects(self::once())->method('redirectForBuyer')->with(42)->willReturn(null);
        $hosted->expects(self::once())->method('buyerState')->with(42)->willReturn($state);
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($state === null ? self::once() : self::never())->method('addSuccessMessage');
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setPath')->with(
            $state === null ? 'sales/order/view' : 'requestquote/request/view',
            $state === null ? ['order_id' => 73] : ['id' => 42]
        )->willReturnSelf();
        $redirect->expects(self::once())->method('setHttpResponseCode')->with(303)->willReturnSelf();
        $redirects = $this->createStub(RedirectFactory::class);
        $redirects->method('create')->willReturn($redirect);
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getMessageManager')->willReturn($messages);
        $context->method('getResultRedirectFactory')->willReturn($redirects);

        $action = new Place(
            $context,
            $config,
            $session,
            $this->createStub(Workflow::class),
            $this->createStub(FormKey::class),
            $checkout,
            $hosted
        );
        self::assertSame($redirect, $action->execute());
    }

    public static function paymentStates(): array
    {
        return [
            'paid' => ['paid'],
            'expired' => ['expired'],
            'checking' => ['checking'],
            'review' => ['review'],
            'offline' => [null],
        ];
    }
}
