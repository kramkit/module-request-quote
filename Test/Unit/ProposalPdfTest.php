<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use DOMDocument;
use DOMXPath;
use KramKit\RequestQuote\Model\ProposalPdf\Document;
use KramKit\RequestQuote\Model\ProposalPdf\Download;
use KramKit\RequestQuote\Model\ProposalPdf\Renderer;
use Magento\Framework\App\Response\HttpInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Filesystem\Driver\File;
use Mpdf\Mpdf;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

final class ProposalPdfTest extends TestCase
{
    public function testProposalKeepsDocumentDataAsTextAndExcludesPrivateFields(): void
    {
        $offer = self::offer();
        $offer['store_name'] = 'Harbor & <img src="https://example.test/cover"> Supplies';
        $offer['items'][0]['options'] = "Engraving: André / 東京\n<annotation content=\"etc/passwd\">\n&lt;b&gt;";
        $offer['message'] = 'Ship from <link rel="stylesheet" href="file:///private/terms"> Rotterdam.';
        $offer['buyer_email'] = 'private@example.test';
        $offer['items'][0]['buyer_note'] = 'Private receiving note';
        $document = new DOMDocument();
        $document->loadHTML(
            '<meta charset="UTF-8">' . ($this->document())->html($offer),
            LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET
        );
        $xpath = new DOMXPath($document);
        $text = str_replace("\u{200B}", '', (string)$xpath->evaluate('normalize-space(//body)'));

        foreach ([
            'Harbor & <img src="https://example.test/cover"> Supplies',
            'Superseded offer',
            'Request #42 · Version 2',
            '2030-01-17 09:00:00 UTC',
            'SKU: HBR-14',
            'Engraving: André / 東京',
            '<annotation content="etc/passwd">',
            '&lt;b&gt;',
            'Ship from <link rel="stylesheet" href="file:///private/terms"> Rotterdam.',
            '0.3333',
            '0.1111 EUR',
            'Prices exclude tax and shipping.',
        ] as $value) {
            self::assertStringContainsString($value, $text);
        }
        self::assertSame(0.0, $xpath->evaluate('count(//img | //annotation | //link | //iframe | //script)'));
        self::assertStringNotContainsString('private@example.test', $text);
        self::assertStringNotContainsString('Private receiving note', $text);
    }

    public function testReturnsMultipageBinaryAndCleansItsPrivateFontWorkspace(): void
    {
        if (!class_exists(Mpdf::class)) {
            self::markTestSkipped('Optional mPDF package is unavailable.');
        }
        $offer = self::offer();
        $offer['items'] = array_fill(0, 75, $offer['items'][0]);
        $offer['items'][0]['options'] .= "\n" . str_repeat('長い製品名', 650);
        $offer['subtotal'] = '8.3325';
        $files = $this->createPartialMock(File::class, ['deleteDirectory']);
        $directory = null;
        $files->expects(self::once())->method('deleteDirectory')->willReturnCallback(
            static function (string $path) use (&$directory): bool {
                $directory = $path;
                self::assertSame(0700, fileperms($path) & 0777);
                return (new File())->deleteDirectory($path);
            }
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        $binary = (new Renderer($this->document(), $files, $logger))->render($offer);

        self::assertIsString($binary);
        self::assertStringStartsWith('%PDF-', $binary);
        self::assertGreaterThan(1, preg_match_all('~/Type /Page\b~', $binary));
        self::assertStringNotContainsString('/Subtype /Link', $binary);
        self::assertNotNull($directory);
        self::assertDirectoryDoesNotExist($directory);
    }

    public function testRendererFailureReturnsFallbackAndRemovesItsWorkspace(): void
    {
        if (!class_exists(Mpdf::class)) {
            self::markTestSkipped('Optional mPDF package is unavailable.');
        }
        $document = $this->createStub(Document::class);
        $document->method('html')->willThrowException(new RuntimeException('Sensitive diagnostic text'));
        $files = $this->createPartialMock(File::class, ['deleteDirectory']);
        $directory = null;
        $files->expects(self::once())->method('deleteDirectory')->willReturnCallback(
            static function (string $path) use (&$directory): bool {
                $directory = $path;
                return (new File())->deleteDirectory($path);
            }
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            'Quote proposal PDF generation failed.',
            ['type' => RuntimeException::class]
        );

        self::assertNull((new Renderer($document, $files, $logger))->render(self::offer()));
        self::assertNotNull($directory);
        self::assertDirectoryDoesNotExist($directory);
    }

    public function testDownloadUsesPrivateAttachmentHeadersAndExactRevisionFilename(): void
    {
        $renderer = $this->createStub(Renderer::class);
        $renderer->method('render')->willReturn('%PDF-proposal');
        $results = $this->createMock(ResultFactory::class);
        $results->expects(self::once())->method('create')->with(ResultFactory::TYPE_RAW)->willReturn(new Raw());
        $headers = [];
        $response = $this->createMock(HttpInterface::class);
        $response->method('setHeader')->willReturnCallback(
            static function (string $name, string $value, bool $replace) use (&$headers, $response): HttpInterface {
                self::assertTrue($replace);
                $headers[$name] = $value;
                return $response;
            }
        );
        $response->expects(self::once())->method('setBody')->with('%PDF-proposal')->willReturnSelf();

        (new Download($renderer, $results))->create(self::offer())->renderResult($response);

        self::assertSame('application/pdf', $headers['Content-Type']);
        self::assertSame('attachment; filename="quote-proposal-42-v2.pdf"', $headers['Content-Disposition']);
        self::assertStringContainsString('private, no-store', $headers['Cache-Control']);
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        self::assertSame('noindex, nofollow', $headers['X-Robots-Tag']);
    }

    public function testMissingPdfLeavesResponseCreationToThePrintablePage(): void
    {
        if (class_exists(Mpdf::class)) {
            $renderer = $this->createStub(Renderer::class);
            $renderer->method('render')->willReturn(null);
        } else {
            $renderer = new Renderer($this->document(), new File(), new NullLogger());
        }
        $results = $this->createMock(ResultFactory::class);
        $results->expects(self::never())->method('create');

        self::assertNull((new Download($renderer, $results))->create(self::offer()));
    }

    private function document(): Document
    {
        $manager = $this->createStub(\Magento\Framework\ObjectManagerInterface::class);
        return new Document(
            new \Magento\Framework\View\TemplateEngine\Php($manager),
            $this->createStub(\Magento\Framework\View\Element\Template::class)
        );
    }

    private static function offer(): array
    {
        return [
            'request_id' => 42,
            'version' => 2,
            'store_name' => 'Harbor Supply',
            'currency' => 'EUR',
            'status' => 'superseded',
            'created_at' => '2030-01-10 09:00:00',
            'expires_at' => '2030-01-17 09:00:00',
            'items' => [[
                'name' => 'Mounting plate',
                'sku' => 'HBR-14',
                'qty' => '0.3333',
                'unit_price' => '0.3333',
                'row_total' => '0.1111',
                'options' => "Finish: zinc\nEngraving: André",
            ]],
            'subtotal' => '0.1111',
            'message' => 'Please allow two days for collection.',
        ];
    }
}
