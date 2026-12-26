<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Controller\Payment\Resume;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Payment\Hosted;
use KramKit\RequestQuote\Model\Workflow;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Response\Http as Response;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Data\Form\FormKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HostedResumeTest extends TestCase
{
    #[DataProvider('actions')]
    public function testOnlyExplicitResumeLeavesTheStore(bool $checkOnly): void
    {
        $request = $this->createStub(Http::class);
        $request->method('getPostValue')->willReturnCallback(
            static fn ($key) => $key === 'id' ? '42' : ($checkOnly ? '1' : null)
        );
        $session = $this->createStub(Session::class);
        $session->method('authenticate')->willReturn(true);
        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $hosted = $this->createMock(Hosted::class);
        $checkout = 'https://checkout.stripe.com/c/pay/cs_test_fixture';
        $hosted->expects(self::once())->method('redirectForBuyer')->with(42)->willReturn($checkout);
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects($checkOnly ? self::once() : self::never())->method('setPath')
            ->with('requestquote/request/view', ['id' => 42])->willReturnSelf();
        $redirect->expects($checkOnly ? self::once() : self::never())->method('setHttpResponseCode')
            ->with(303)->willReturnSelf();
        $factory = $this->createStub(RedirectFactory::class);
        $factory->method('create')->willReturn($redirect);
        $response = $this->createMock(Response::class);
        $response->expects($checkOnly ? self::never() : self::once())->method('setRedirect')
            ->with($checkout, 303)->willReturnSelf();
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResponse')->willReturn($response);
        $context->method('getResultRedirectFactory')->willReturn($factory);
        $action = new Resume(
            $context,
            $config,
            $session,
            $this->createStub(Workflow::class),
            $this->createStub(FormKey::class),
            $hosted
        );
        self::assertSame($checkOnly ? $redirect : $response, $action->execute());
    }

    public static function actions(): array
    {
        return ['status only' => [true], 'resume checkout' => [false]];
    }
}
