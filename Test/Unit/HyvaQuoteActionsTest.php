<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Block\Buyer\ListAction;
use KramKit\RequestQuote\Block\Buyer\ProductAction;
use Magento\Catalog\Model\Product;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[AllowMockObjectsWithoutExpectations]
class HyvaQuoteActionsTest extends TestCase
{
    public function testProductUsesExistingProductFormAndQuoteAction(): void
    {
        $product = $this->product('configurable', true);
        $block = $this->createPartialMock(ProductAction::class, ['getProduct', 'getUrl']);
        $block->method('getProduct')->willReturn($product);
        $block->method('getUrl')->willReturn('/requestquote/request/edit');
        $html = $this->render('product-add', $block);
        self::assertStringContainsString('form="product_addtocart_form"', $html);
        self::assertStringContainsString('formaction="/requestquote/request/edit"', $html);
        self::assertStringContainsString('name="quote_action" value="product"', $html);
        self::assertStringNotContainsString('<script', $html);
    }

    public function testSimpleListActionSubmitsItsProductFormAndOptionsLinkToProduct(): void
    {
        $block = $this->createPartialMock(ListAction::class, ['getUrl']);
        $block->expects(self::once())->method('getUrl')->willReturn('/requestquote/request/edit');
        $product = $this->product('simple', true);
        $block->setProduct($product);
        $html = $this->render('list-add', $block);
        self::assertStringContainsString('formaction="/requestquote/request/edit"', $html);
        self::assertStringContainsString('name="quote_action" value="product"', $html);
        self::assertStringNotContainsString('<form', $html);
        $product->setData('has_options', 1);
        $block->setProduct($this->product('virtual', true)->setName('Café gift card'));
        $html = $this->render('list-add', $block);
        self::assertStringContainsString('formaction="/requestquote/request/edit"', $html);
        self::assertStringContainsString('Café gift card', html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $block->setProduct($product);
        $html = $this->render('list-add', $block);
        self::assertStringContainsString('href="/product"', $html);
        self::assertStringNotContainsString('formaction=', $html);
    }

    public function testListActionWithoutTemplateSkipsBlockRendering(): void
    {
        $block = $this->createPartialMock(ListAction::class, ['getUrl']);
        $block->expects(self::never())->method('getUrl');
        self::assertSame('', $block->toHtml());
    }

    public function testEachTemplateIsResolvedOnceWhileEachProductIsRenderedSeparately(): void
    {
        $block = $this->getMockBuilder(ListAction::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getTemplateFile', 'fetchView'])
            ->getMock();
        $block->expects(self::exactly(2))->method('getTemplateFile')
            ->willReturnOnConsecutiveCalls('theme/template-a.phtml', 'theme/template-b.phtml');
        $block->expects(self::exactly(3))->method('fetchView')
            ->willReturnCallback(static fn(string $file) => $file . ' ' . $block->getProduct()->getId());
        $render = new \ReflectionMethod(ListAction::class, '_toHtml');
        $block->setTemplate('first');
        $block->setProduct($this->product('simple', true)->setId(2));
        self::assertSame('theme/template-a.phtml 2', $render->invoke($block));
        $block->setProduct($this->product('virtual', true)->setId(3));
        self::assertSame('theme/template-a.phtml 3', $render->invoke($block));
        $block->setTemplate('second');
        self::assertSame('theme/template-b.phtml 3', $render->invoke($block));
        $block->setTemplate(null);
        self::assertSame('', $render->invoke($block));
    }

    public function testUnsupportedListItemsDoNotRenderTheTemplate(): void
    {
        $block = $this->createPartialMock(ListAction::class, ['getUrl']);
        $block->setTemplate('KramKit_RequestQuote::buyer/list-add.phtml');
        $block->expects(self::never())->method('getUrl');
        self::assertSame('', $block->toHtml());
        foreach (['downloadable', 'grouped', 'bundle'] as $type) {
            $block->setProduct($this->product($type, true));
            self::assertSame('', $block->toHtml());
        }
    }

    public function testLumaPostAttributesPreserveTheUrlAndProductForEachCard(): void
    {
        $url = "https://shop.example.test/offer/?a=1&b='x&copy;<q>\"";
        $name = 'Café "tea" <img src=x> & \'sugar\'';
        $block = $this->createPartialMock(ListAction::class, ['getUrl']);
        $block->expects(self::once())->method('getUrl')->with(
            'requestquote/request/edit',
            ['_secure' => true]
        )->willReturn($url);
        foreach (['simple' => 7, 'virtual' => 420] as $type => $id) {
            $block->setProduct($this->product($type, true)->setId($id)->setName($name));
            $html = $this->render('list-add', $block, 'buyer');
            $dom = new \DOMDocument();
            $dom->loadHTML('<meta charset="UTF-8">' . $html);
            $button = $dom->getElementsByTagName('button')->item(0);
            self::assertNotNull($button);
            self::assertSame(0, $dom->getElementsByTagName('img')->length);
            self::assertSame('Add to Quote List: ' . $name, $button->getAttribute('aria-label'));
            self::assertSame([
                'action' => $url,
                'data' => ['quote_action' => 'product', 'product' => $id],
            ], json_decode($button->getAttribute('data-post'), true, flags: JSON_THROW_ON_ERROR));
        }

        foreach (['simple', 'configurable'] as $type) {
            $block->setProduct($this->product($type, true)->setData('has_options', $type === 'simple'));
            $html = $this->render('list-add', $block, 'buyer');
            self::assertStringContainsString('href="/product"', $html);
            self::assertStringNotContainsString('data-post=', $html);
        }
    }

    private function product(string $type, bool $saleable): Product
    {
        $product = $this->createPartialMock(Product::class, ['isSaleable', 'getProductUrl']);
        $product->method('isSaleable')->willReturn($saleable);
        $product->method('getProductUrl')->willReturn('/product');
        $product->setData(['type_id' => $type, 'name' => 'Workshop apron', 'has_options' => 0]);
        return $product;
    }

    private function render(string $template, object $block, string $directory = 'hyva'): string
    {
        $escaper = new Escaper();
        (new ReflectionProperty(Escaper::class, 'escaper'))->setValue($escaper, new ZendEscaper());
        (new ReflectionProperty(Escaper::class, 'translateInline'))->setValue($escaper, $this->createStub(InlineInterface::class));
        ob_start();
        try {
            require dirname(__DIR__, 2) . '/view/frontend/templates/' . $directory . '/' . $template . '.phtml';
            return (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
