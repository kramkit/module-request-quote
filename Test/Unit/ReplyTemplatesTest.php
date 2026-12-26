<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Model\Admin\ReplyTemplates;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReplyTemplatesTest extends TestCase
{
    private const TEMPLATE = "Merci für Ihre Anfrage.\nOferta <b>detalle</b> {{var customer.email}} %1";

    public function testOnlyListsValidTemplatesForTheRequestStoreAndReturnsLiteralText(): void
    {
        $templates = $this->templates();
        $choices = $templates->choices(9);
        self::assertSame([1], array_keys($choices));
        self::assertSame('Template 1: Merci für Ihre Anfrage.', (string)$choices[1]);
        self::assertSame([], $templates->choices(99));
        self::assertSame(self::TEMPLATE, $templates->preview(9, '', '1', null));
        self::assertSame('Thank you.', $templates->preview(4, '', '1', null));
    }

    public function testAppendingPreservesExistingTextAndPlainTemplateContent(): void
    {
        $message = "Prix validé.\n";
        self::assertSame(
            $message . "\n\n" . self::TEMPLATE,
            $this->templates()->preview(9, $message, '1', '1')
        );
    }

    #[DataProvider('invalidSelections')]
    public function testRefusesUnknownOrUnsafeTemplatePreviews(
        int $store,
        string $message,
        mixed $template,
        mixed $append,
        string $error
    ): void {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($error);
        $this->templates()->preview($store, $message, $template, $append);
    }

    public static function invalidSelections(): array
    {
        return [
            [9, 'Keep this draft.', '1', null, 'Select Append to message'],
            [9, ' ', '1', ['1'], 'Select Append to message'],
            [9, str_repeat('é', 2000), '1', '1', '2,000 characters or fewer'],
            [5, '', '1', null, 'Choose an available reply template'],
            [9, '', '2', null, 'Choose an available reply template'],
            [9, '', '3', null, 'Choose an available reply template'],
            [9, '', ['1'], null, 'Choose an available reply template'],
        ];
    }

    private function templates(): ReplyTemplates
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnMap([
            ['kramkit_requestquote/sales_reply/template_1', 'store', 9, "  "
                . str_replace("\n", "\r\n", self::TEMPLATE) . "\r\n"],
            ['kramkit_requestquote/sales_reply/template_2', 'store', 9, "\u{200B}"],
            ['kramkit_requestquote/sales_reply/template_3', 'store', 9, "Bad\x00text"],
            ['kramkit_requestquote/sales_reply/template_1', 'store', 4, 'Thank you.'],
        ]);
        return new ReplyTemplates($config);
    }
}
