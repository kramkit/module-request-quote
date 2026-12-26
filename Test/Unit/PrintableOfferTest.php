<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use DOMDocument;
use DOMXPath;
use KramKit\RequestQuote\Block\Buyer\QuotePage;
use KramKit\RequestQuote\Model\OfferCalculator;
use KramKit\RequestQuote\Model\PrintableOffer;
use Magento\Framework\Escaper;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class PrintableOfferTest extends TestCase
{
    public function testOlderProposalUsesItsOwnPricesDatesAndSellerMessage(): void
    {
        $request = self::request();
        $request['status'] = 'ordered';
        $proposal = (new PrintableOffer(new OfferCalculator()))->build(
            $request,
            2,
            'Harbor Supply',
            '2030-01-21 10:00:00'
        );

        self::assertSame('superseded', $proposal['status']);
        self::assertSame('2030-01-10 09:00:00', $proposal['created_at']);
        self::assertSame('2030-01-17 09:00:00', $proposal['expires_at']);
        self::assertSame('Dispatch from <strong>Rotterdam</strong>.', $proposal['message']);
        self::assertSame('0.3333', $proposal['items'][0]['unit_price']);
        self::assertSame('0.1111', $proposal['items'][0]['row_total']);
        self::assertSame('14.6111', $proposal['subtotal']);
        self::assertArrayNotHasKey('customer_email', $proposal);
        self::assertArrayNotHasKey('buyer_note', $proposal['items'][0]);
        self::assertArrayNotHasKey('target_price', $proposal['items'][0]);
    }

    #[DataProvider('offerStatuses')]
    public function testLabelsTheRequestedOfferState(string $requestStatus, string $now, string $expected): void
    {
        $request = self::request();
        $request['status'] = $requestStatus;
        $offer = (new PrintableOffer(new OfferCalculator()))->build($request, 4, 'Harbor Supply', $now);

        self::assertSame($expected, $offer['status']);
    }

    public static function offerStatuses(): iterable
    {
        yield 'current' => ['offered', '2030-01-21 10:00:00', 'current'];
        yield 'expiry boundary' => ['offered', '2030-01-27 09:00:00', 'expired'];
        yield 'already expired' => ['expired', '2030-01-27 09:00:01', 'expired'];
        yield 'countered' => ['countered', '2030-01-22 10:00:00', 'outdated'];
        yield 'declined' => ['declined', '2030-01-21 10:00:00', 'outdated'];
        yield 'accepted' => ['accepted', '2030-01-21 10:00:00', 'accepted'];
        yield 'ordered after expiry' => ['ordered', '2030-01-28 10:00:00', 'ordered'];
    }

    #[DataProvider('missingOfferVersions')]
    public function testRejectsMissingAndNonSellerOfferVersions(int $version): void
    {
        $request = self::request();
        $request['history'][] = ['version' => 5, 'action' => 'offer', 'actor_type' => 'buyer'];
        $this->expectException(NoSuchEntityException::class);

        (new PrintableOffer(new OfferCalculator()))->build($request, $version, 'Harbor Supply', '2030-01-21 10:00:00');
    }

    public static function missingOfferVersions(): iterable
    {
        yield 'buyer counteroffer event' => [3];
        yield 'wrong actor' => [5];
        yield 'absent' => [8];
    }

    public function testRejectsARecordedSubtotalThatDoesNotMatchTheRecomputedPrices(): void
    {
        $request = self::request();
        $request['history'][0]['subtotal'] = '14.0000';
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The recorded prices could not be verified.');

        (new PrintableOffer(new OfferCalculator()))->build($request, 2, 'Harbor Supply', '2030-01-21 10:00:00');
    }

    public function testDocumentShowsOfferDetailsWithNoBuyerNotesOrActionButtons(): void
    {
        $offer = (new PrintableOffer(new OfferCalculator()))->build(
            self::request(),
            2,
            'Harbor Supply & Parts',
            '2030-01-21 10:00:00'
        );
        $xpath = $this->render($offer);
        $article = '//article';
        $text = (string)$xpath->evaluate("normalize-space({$article})");

        foreach (['Quote Proposal', 'Request #19, Version 2', 'Harbor Supply & Parts', 'Superseded offer', 'SKU: KIT-A',
            'Finish: Zinc', '0.3333', '0.1111', '14.6111 EUR', 'Dispatch from <strong>Rotterdam</strong>.'] as $value) {
            self::assertStringContainsString($value, $text);
        }
        self::assertSame(1.0, $xpath->evaluate("count({$article}//time[@datetime='2030-01-17T09:00:00Z'])"));
        self::assertSame(0.0, $xpath->evaluate("count({$article}//button | {$article}//form | {$article}//script)"));
        self::assertSame('Superseded offer', $xpath->evaluate("normalize-space({$article}//strong)"));
        self::assertStringNotContainsString('Private receiving note', $text);
        self::assertStringNotContainsString('buyer@example.test', $text);
    }

    private static function request(): array
    {
        return [
            'request_id' => '19',
            'version' => '4',
            'status' => 'offered',
            'currency' => 'EUR',
            'subtotal' => '14.1333',
            'customer_email' => 'buyer@example.test',
            'expires_at' => '2030-01-27 09:00:00',
            'items' => [
                ['item_id' => '7', 'name' => 'Mounting kit', 'sku' => 'KIT-A', 'options' => 'Finish: Zinc',
                    'qty' => '0.3333', 'unit_price' => '0.4000', 'row_total' => '0.1333',
                    'buyer_note' => 'Private receiving note', 'target_price' => '0.3000'],
                ['item_id' => '8', 'name' => 'Bearing', 'sku' => 'BER-2', 'options' => '',
                    'qty' => '2.0000', 'unit_price' => '7.0000', 'row_total' => '14.0000'],
            ],
            'history' => [
                ['version' => '2', 'action' => 'offer', 'actor_type' => 'seller', 'subtotal' => '14.6111',
                    'prices' => [7 => '0.3333', 8 => '7.2500'], 'message' => 'Dispatch from <strong>Rotterdam</strong>.',
                    'created_at' => '2030-01-10 09:00:00', 'expires_at' => '2030-01-17 09:00:00'],
                ['version' => '3', 'action' => 'counter', 'actor_type' => 'buyer', 'message' => 'Buyer message'],
                ['version' => '4', 'action' => 'offer', 'actor_type' => 'seller', 'subtotal' => '14.1333',
                    'prices' => [7 => '0.4000', 8 => '7.0000'], 'message' => 'Updated price',
                    'created_at' => '2030-01-20 09:00:00', 'expires_at' => '2030-01-27 09:00:00'],
            ],
        ];
    }

    private function render(array $offer): DOMXPath
    {
        $block = $this->createPartialMock(QuotePage::class, ['getUrl']);
        $block->expects($this->once())->method('getUrl')
            ->with('requestquote/request/view', ['id' => 19, '_secure' => true])
            ->willReturn('/requestquote/request/view/id/19');
        $block->setData('printable_offer', $offer);
        $escaper = new Escaper();
        (new ReflectionProperty(Escaper::class, 'escaper'))->setValue($escaper, new ZendEscaper());
        (new ReflectionProperty(Escaper::class, 'translateInline'))->setValue(
            $escaper,
            $this->createStub(InlineInterface::class)
        );

        ob_start();
        try {
            require dirname(__DIR__, 2) . '/view/frontend/templates/buyer/print-offer.phtml';
            $html = (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $document = new DOMDocument();
        $document->loadHTML('<meta charset="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        return new DOMXPath($document);
    }
}
