<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Block\Buyer\QuotePage;
use KramKit\RequestQuote\Block\Guest\Portal;
use KramKit\RequestQuote\Controller\Guest\PrintOffer as GuestPrint;
use KramKit\RequestQuote\Controller\Request\PrintOffer as BuyerPrint;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\Guest\Identity;
use KramKit\RequestQuote\Model\OfferCalculator;
use KramKit\RequestQuote\Model\PrintableOffer;
use KramKit\RequestQuote\Model\ProposalPdf\Download;
use KramKit\RequestQuote\Model\Query;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Response\HttpInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\NotFoundException;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config as PageConfig;
use Magento\Framework\View\Page\Title;
use Magento\Framework\View\Result\Page;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ProposalPdfActionTest extends TestCase
{
    #[DataProvider('scopes')]
    public function testDownloadReceivesOnlyTheRequestedHistoricalSellerOffer(bool $guest): void
    {
        $query = $this->createMock(Query::class);
        $query->expects(self::once())->method($guest ? 'getForGuest' : 'getForBuyer')
            ->with(42)->willReturn(self::quote());
        $query->expects(self::never())->method($guest ? 'getForBuyer' : 'getForGuest');
        $download = $this->createMock(Download::class);
        $result = new Raw();
        $download->expects(self::once())->method('create')->with(self::callback(static function (array $offer): bool {
            self::assertSame(2, $offer['version']);
            self::assertSame('superseded', $offer['status']);
            self::assertSame('Harbor Supply', $offer['store_name']);
            self::assertSame('2.0000', $offer['subtotal']);
            self::assertSame('Original offer', $offer['message']);
            return true;
        }))->willReturn($result);

        self::assertSame($result, $this->action($guest, $this->context(), $query, $download)->execute());
    }

    #[DataProvider('scopes')]
    public function testUnavailablePdfOpensTheSamePrivatePrintableRevision(bool $guest): void
    {
        $query = $this->createStub(Query::class);
        $query->method($guest ? 'getForGuest' : 'getForBuyer')->willReturn(self::quote());
        $download = $this->createStub(Download::class);
        $download->method('create')->willReturn(null);
        $block = (new ReflectionClass($guest ? Portal::class : QuotePage::class))->newInstanceWithoutConstructor();
        $layout = $this->createMock(LayoutInterface::class);
        $layout->expects(self::once())->method('getBlock')->with(
            $guest ? 'kramkit.requestquote.guest' : 'kramkit.requestquote.page'
        )->willReturn($block);
        $config = $this->createStub(PageConfig::class);
        $config->method('getTitle')->willReturn($this->createStub(Title::class));
        $page = $this->createPartialMock(Page::class, ['getConfig', 'getLayout']);
        $page->expects(self::once())->method('getConfig')->willReturn($config);
        $page->expects(self::once())->method('getLayout')->willReturn($layout);
        $results = $this->createMock(ResultFactory::class);
        $results->expects(self::once())->method('create')->with(ResultFactory::TYPE_PAGE)->willReturn($page);
        $context = $this->context();
        $context->method('getResultFactory')->willReturn($results);

        self::assertSame($page, $this->action($guest, $context, $query, $download)->execute());
        self::assertTrue($block->getData('offer_pdf_unavailable'));
        self::assertSame(2, $block->getData('printable_offer')['version']);
    }

    #[DataProvider('unavailableOffers')]
    public function testRequestsOutsideScopeAndNonOfferVersionsNeverReachTheRenderer(bool $guest, int $version): void
    {
        $query = $this->createMock(Query::class);
        $lookup = $query->expects(self::once())->method($guest ? 'getForGuest' : 'getForBuyer')->with(42);
        if ($version === 2) {
            $lookup->willThrowException(new NoSuchEntityException(__('Quote request not found.')));
        } else {
            $lookup->willReturn(self::quote());
        }
        $download = $this->createMock(Download::class);
        $download->expects(self::never())->method('create');

        $this->expectException(NotFoundException::class);
        $this->action($guest, $this->context($version), $query, $download)->execute();
    }

    #[DataProvider('scopes')]
    public function testUnauthenticatedBuyerOrUnverifiedGuestCannotLoadTheQuote(bool $guest): void
    {
        $context = $this->context();
        if ($guest) {
            $redirect = $this->createPartialMock(Redirect::class, ['setPath']);
            $redirect->expects(self::once())->method('setPath')->with('requestquote/guest/index', [
                '_secure' => true, '_nosid' => true,
            ])->willReturnSelf();
            $factory = $this->createStub(RedirectFactory::class);
            $factory->method('create')->willReturn($redirect);
            $context->method('getResultRedirectFactory')->willReturn($factory);
            $result = $redirect;
        } else {
            $result = $this->createStub(HttpInterface::class);
            $context->method('getResponse')->willReturn($result);
        }
        $query = $this->createMock(Query::class);
        $query->expects(self::never())->method('getForGuest');
        $query->expects(self::never())->method('getForBuyer');
        $download = $this->createMock(Download::class);
        $download->expects(self::never())->method('create');

        self::assertSame($result, $this->action($guest, $context, $query, $download, false)->execute());
    }

    public static function scopes(): array
    {
        return ['signed-in buyer' => [false], 'verified guest' => [true]];
    }

    public static function unavailableOffers(): array
    {
        return [
            'outside buyer scope' => [false, 2],
            'outside guest scope' => [true, 2],
            'buyer counteroffer' => [false, 3],
            'guest counteroffer' => [true, 3],
        ];
    }

    private function action(
        bool $guest,
        Context $context,
        Query $query,
        Download $download,
        bool $authorized = true
    ): BuyerPrint|GuestPrint {
        $store = $this->createStub(Store::class);
        $store->method('getFrontendName')->willReturn('Harbor Supply');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $printable = new PrintableOffer(new OfferCalculator());
        if ($guest) {
            $identity = $this->createStub(Identity::class);
            $identity->method('isVerified')->willReturn($authorized);
            return new GuestPrint($context, $identity, $query, $printable, $stores, $download);
        }

        $session = $this->createStub(Session::class);
        $session->method('authenticate')->willReturn($authorized);
        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturn(true);
        return new BuyerPrint($context, $config, $session, $query, $printable, $stores, $download);
    }

    private function context(int $version = 2): Context
    {
        $request = $this->createStub(Http::class);
        $request->method('getParam')->willReturnMap([
            ['id', null, '42'], ['version', null, $version], ['format', null, 'pdf'],
        ]);
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        return $context;
    }

    private static function quote(): array
    {
        $offer = ['action' => 'offer', 'actor_type' => 'seller', 'created_at' => '2030-01-10 09:00:00',
            'expires_at' => '2030-01-17 09:00:00'];
        return [
            'request_id' => 42,
            'store_id' => 5,
            'status' => 'offered',
            'currency' => 'EUR',
            'items' => [['item_id' => 7, 'name' => 'Mounting plate', 'sku' => 'HBR-14',
                'qty' => '2.0000', 'options' => 'Finish: zinc']],
            'history' => [
                $offer + ['version' => 2, 'subtotal' => '2.0000', 'prices' => [7 => '1.0000'],
                    'message' => 'Original offer'],
                ['version' => 3, 'action' => 'counter', 'actor_type' => 'buyer'],
                $offer + ['version' => 4, 'subtotal' => '4.0000', 'prices' => [7 => '2.0000'],
                    'message' => 'Updated offer'],
            ],
        ];
    }
}
