<?php

declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use DOMDocument;
use DOMXPath;
use KramKit\RequestQuote\Block\Buyer\QuotePage;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class QuoteListFormTest extends TestCase
{
    public function testSendSubmitsTheSameEditableListAndMessageAsSave(): void
    {
        $basket = $this->basket();
        $xpath = $this->render($basket);
        $form = '//form[@method="post" and @action="/requestquote/request/edit" and input[@value="update"]]';
        $line = 'lines[' . $basket['items'][0]['key'] . ']';

        self::assertSame(1.0, $xpath->evaluate("count({$form}//button[@formaction='/requestquote/request/send'])"));
        self::assertSame(1.0, $xpath->evaluate("count({$form}//button[not(@formaction)])"));
        foreach (['form_key' => 'form-key', 'revision' => '7', 'fingerprint' => $basket['fingerprint'],
            'submission_token' => str_repeat('c', 32), $line . '[qty]' => '2.5', $line . '[target_price]' => '4.75',
            $line . '[remove]' => '1'] as $name => $value) {
            self::assertSame($value, $xpath->evaluate("string({$form}//input[@name='{$name}']/@value)"));
        }
        self::assertSame(1.0, $xpath->evaluate(
            "count({$form}//input[@type='checkbox' and @name='{$line}[remove]' and not(@checked)])"
        ));
        self::assertSame('Markierung für Köln', $xpath->evaluate("string({$form}//textarea[@name='{$line}[buyer_note]'])"));
        self::assertSame('Delivery to Porto', $xpath->evaluate("string({$form}//textarea[@name='message'])"));
        self::assertSame(3.0, $xpath->evaluate('count(//form//input[@name="form_key"])'));
        self::assertSame(1.0, $xpath->evaluate('count(//label[@for="quote-item-0-qty"])'));
    }

    public function testCorrectableValuesAndErrorsAreRenderedAsText(): void
    {
        $basket = $this->basket();
        $key = $basket['items'][0]['key'];
        $xpath = $this->render($basket, [
            'error' => 'Review <strong>ALP-70</strong>',
            'text' => "ALP-70\t5",
            'message' => 'Deliver to Lyon & Porto',
            'lines' => [$key => ['qty' => '0', 'target_price' => '', 'buyer_note' => '</textarea>', 'remove' => true]],
        ]);

        self::assertSame('Review <strong>ALP-70</strong>', $xpath->evaluate('normalize-space(//*[@role="alert"])'));
        self::assertSame(0.0, $xpath->evaluate('count(//*[@role="alert"]/strong)'));
        self::assertSame('0', $xpath->evaluate('string(//input[@id="quote-item-0-qty"]/@value)'));
        self::assertSame('', $xpath->evaluate('string(//input[@id="quote-item-0-target"]/@value)'));
        self::assertSame('</textarea>', $xpath->evaluate('string(//textarea[@id="quote-item-0-note"])'));
        self::assertSame('Deliver to Lyon & Porto', $xpath->evaluate('string(//textarea[@name="message"])'));
        self::assertSame("ALP-70\t5", $xpath->evaluate('string(//textarea[@name="text"])'));
        self::assertSame(1.0, $xpath->evaluate('count(//input[@id="quote-item-0-remove" and @checked])'));
    }

    public function testEmptyListOffersWaysToAddProductsAndAnUnavailableListHasNoForms(): void
    {
        $basket = $this->basket();
        $basket['items'] = [];
        $xpath = $this->render($basket);
        self::assertSame(2.0, $xpath->evaluate('count(//form)'));
        self::assertSame(1.0, $xpath->evaluate('count(//form[input[@value="import"]]//textarea[@required])'));
        self::assertSame(1.0, $xpath->evaluate('count(//form[input[@value="cart"]]//button[@type="submit"])'));
        self::assertSame(0.0, $xpath->evaluate('count(//button[@formaction])'));
        self::assertSame(0.0, $this->render(null, ['error' => 'Unavailable'])->evaluate('count(//form)'));
    }

    public function testTemplatesUseTheEditableListAndSeparateReviewedActions(): void
    {
        $templates = [['template_id' => 11, 'revision' => 3, 'name' => 'Café <img>', 'currency' => 'EUR']];
        $basket = $this->basket();
        $xpath = $this->render($basket, [], $templates);
        $edit = '//form[input[@name="quote_action" and @value="update"]]';
        $delete = '//form[input[@name="template_action" and @value="delete"]]';
        $review = '//a[@href="/requestquote/request/templateview/id/11"]';

        foreach (['save', 'replace'] as $action) {
            self::assertSame(1.0, $xpath->evaluate("count({$edit}//button[@name='template_action' and @value='{$action}'"
                . " and @formaction='/requestquote/request/template'])"));
        }
        self::assertSame(1.0, $xpath->evaluate("count({$edit}//input[@name='confirm_replace' and not(@checked)])"));
        self::assertSame('11:3', $xpath->evaluate("string({$edit}//select[@name='template_ref']/option[2]/@value)"));
        self::assertSame('Café <img>', $xpath->evaluate('normalize-space(//*[@id="quote-list-template-11"])'));
        self::assertSame(0.0, $xpath->evaluate('count(//*[@id="quote-list-template-11"]/img)'));
        self::assertSame('Review Template', $xpath->evaluate("normalize-space({$review})"));
        self::assertSame(1.0, $xpath->evaluate("count({$delete}//input[@name='confirm_delete' and @required and not(@checked)])"));
        $this->assertTemplatePost($xpath, $delete);
        self::assertSame(0.0, $xpath->evaluate('count(//input[@name="template_action" and @value="append"])'));

        $basket['items'] = [];
        $xpath = $this->render($basket, [], $templates);
        self::assertSame(1.0, $xpath->evaluate("count({$review})"));
        self::assertSame(0.0, $xpath->evaluate("count({$edit})"));
    }

    public function testPreviewShowsEscapedDetailsAndPostsTheReviewedRevisions(): void
    {
        $block = $this->createPartialMock(QuotePage::class, ['getUrl', 'getBlockHtml']);
        $block->method('getUrl')->willReturnCallback(static fn (string $route): string => '/' . $route);
        $block->method('getBlockHtml')->with('formkey')->willReturn('<input type="hidden" name="form_key" value="form-key">');
        $block->setData([
            'basket_revision' => 0,
            'list_template' => [
                'template_id' => 11, 'revision' => 3, 'name' => 'Café <script>', 'currency' => 'EUR',
                'items' => $this->basket()['items'], 'message' => 'Delivery to Porto & Lyon',
            ],
        ]);
        $xpath = $this->renderPage($block, $this->escaper(), 'template-preview');
        $append = '//form[input[@name="template_action" and @value="append"]]';
        self::assertSame('Café <script>', $xpath->evaluate('normalize-space(//*[@id="quote-template-preview"])'));
        self::assertSame(0.0, $xpath->evaluate('count(//script)'));
        self::assertSame('Workshop apron', $xpath->evaluate('normalize-space(//article/h3)'));
        foreach (['SKU' => 'ALP-70', 'Quantity' => '2.5', 'Selected options' => 'Color: Red', 'Target unit price' => '4.75 EUR']
            as $label => $value
        ) {
            self::assertSame($value, $xpath->evaluate("normalize-space(//dt[text()='{$label}']/following-sibling::dd)"));
        }
        self::assertSame('Markierung für Köln', $xpath->evaluate('normalize-space(//article/p/span)'));
        self::assertSame('Delivery to Porto & Lyon', $xpath->evaluate('normalize-space(//section[@aria-labelledby="quote-template-message"]/p)'));
        self::assertSame('Back to My Quote List', $xpath->evaluate('normalize-space(//a[@href="/requestquote/request/basket"])'));
        self::assertSame('0', $xpath->evaluate("string({$append}/input[@name='revision']/@value)"));
        $this->assertTemplatePost($xpath, $append);
    }

    private function assertTemplatePost(DOMXPath $xpath, string $form): void
    {
        self::assertSame('post', $xpath->evaluate("string({$form}/@method)"));
        self::assertSame('/requestquote/request/template', $xpath->evaluate("string({$form}/@action)"));
        foreach (['template_id' => '11', 'template_revision' => '3', 'form_key' => 'form-key'] as $name => $value) {
            self::assertSame($value, $xpath->evaluate("string({$form}/input[@name='{$name}']/@value)"));
        }
    }

    private function render(?array $basket, array $input = [], ?array $templates = null): DOMXPath
    {
        $block = $this->createPartialMock(QuotePage::class, ['getUrl', 'getBlockHtml', 'getChildHtml']);
        $block->method('getUrl')->willReturnCallback(static fn (string $route): string => '/' . $route);
        $block->method('getBlockHtml')->with('formkey')->willReturn(
            '<input type="hidden" name="form_key" value="form-key">'
        );
        $block->setData([
            'basket' => $basket, 'basket_input' => $input, 'submission_token' => str_repeat('c', 32),
            'list_templates' => $templates,
        ]);
        $escaper = $this->escaper();
        if ($templates) {
            $child = $this->createPartialMock(Template::class, ['getUrl', 'getBlockHtml', 'getParentBlock']);
            $child->expects(self::once())->method('getParentBlock')->willReturn($block);
            $child->method('getUrl')->willReturnCallback(static fn (string $route, array $params = []): string =>
                '/' . $route . (isset($params['id']) ? '/id/' . $params['id'] : ''));
            $child->method('getBlockHtml')->willReturn('<input type="hidden" name="form_key" value="form-key">');
            $block->method('getChildHtml')->willReturnCallback(static function () use ($child, $escaper): string {
                $block = $child;
                ob_start();
                try {
                    require dirname(__DIR__, 2) . '/view/frontend/templates/buyer/list-templates.phtml';
                    return (string)ob_get_contents();
                } finally {
                    ob_end_clean();
                }
            });
        }

        return $this->renderPage($block, $escaper, 'basket');
    }

    private function escaper(): Escaper
    {
        $escaper = new Escaper();
        (new ReflectionProperty(Escaper::class, 'escaper'))->setValue($escaper, new ZendEscaper());
        (new ReflectionProperty(Escaper::class, 'translateInline'))->setValue(
            $escaper,
            $this->createStub(InlineInterface::class)
        );
        return $escaper;
    }

    private function renderPage(QuotePage $block, Escaper $escaper, string $template): DOMXPath
    {
        ob_start();
        try {
            require dirname(__DIR__, 2) . '/view/frontend/templates/buyer/' . $template . '.phtml';
            $html = (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $document = new DOMDocument();
        $document->loadHTML('<meta charset="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        return new DOMXPath($document);
    }

    private function basket(): array
    {
        return [
            'revision' => 7,
            'currency' => 'EUR',
            'message' => 'Delivery to Porto',
            'fingerprint' => str_repeat('a', 64),
            'items' => [[
                'key' => str_repeat('b', 64),
                'product_id' => 70,
                'name' => 'Workshop apron',
                'sku' => 'ALP-70',
                'options' => 'Color: Red',
                'qty' => '2.5000',
                'target_price' => '4.75',
                'buyer_note' => 'Markierung für Köln',
            ]],
        ];
    }
}
