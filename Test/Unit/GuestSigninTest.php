<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Controller\Guest\Signin;
use KramKit\RequestQuote\Model\Guest\Identity;
use Magento\Customer\Model\Account\Redirect as AccountRedirect;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Url\EncoderInterface;
use Magento\Framework\UrlInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GuestSigninTest extends TestCase
{
    #[DataProvider('sessions')]
    public function testClaimLoginSelectsOnlyTheCurrentStorePortal(int $customer, bool $oldCookie): void
    {
        $portal = 'https://store.example.test/requestquote/guest/index/';
        $identity = $this->createMock(Identity::class);
        $identity->expects(self::once())->method('storeId')->willReturn(1);
        $identity->method('customerId')->willReturn($customer);
        $session = $this->createMock(Session::class);
        $accountRedirect = $this->createMock(AccountRedirect::class);
        $accountRedirect->expects($customer ? self::never() : self::once())->method('getRedirectCookie')
            ->willReturn($oldCookie ? '/requestquote/request/view/id/8/' : null);
        $accountRedirect->expects(!$customer && $oldCookie ? self::once() : self::never())
            ->method('clearRedirectCookie');
        $session->expects($customer ? self::never() : self::once())->method('setBeforeAuthUrl')->with($portal);
        $session->expects($customer ? self::never() : self::once())->method('setAfterAuthUrl')->with($portal);
        $params = ['_secure' => true, '_nosid' => true];
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturnMap([['requestquote/guest/index', $params, $portal]]);
        $encoder = $this->createStub(EncoderInterface::class);
        $encoder->method('encode')->willReturnMap([[$portal, 'encoded-portal']]);
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects(self::once())->method('setPath')->with(
            $customer ? 'requestquote/guest/index' : 'customer/account/login',
            $customer ? $params : $params + ['referer' => 'encoded-portal']
        )->willReturnSelf();
        $redirect->expects(self::once())->method('setHeader')->with(
            'Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0', true
        )->willReturnSelf();
        $redirect->expects(self::once())->method('setHttpResponseCode')->with(302)->willReturnSelf();
        $factory = $this->createStub(RedirectFactory::class);
        $factory->method('create')->willReturn($redirect);
        $context = $this->createStub(Context::class);
        $context->method('getUrl')->willReturn($url);
        $context->method('getRequest')->willReturn($this->createStub(Http::class));
        $context->method('getResultRedirectFactory')->willReturn($factory);

        $action = new Signin($context, $identity, $session, $encoder, $accountRedirect);
        self::assertSame($redirect, $action->execute());
    }

    public static function sessions(): array
    {
        return [
            'new guest' => [0, false],
            'stale checkout destination' => [0, true],
            'already signed in' => [14, true],
        ];
    }
}
