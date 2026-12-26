<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use DOMDocument;
use DOMXPath;
use KramKit\RequestQuote\Block\Buyer\QuotePage;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class CheckoutFormTest extends TestCase
{
    public function testConfirmationSubmitsTheVisibleSelectionsAndRequiredAgreements(): void
    {
        $xpath = $this->render($this->review());
        $form = '//form[@method="post" and @action="/requestquote/request/recalculate"]';

        self::assertSame(1.0, $xpath->evaluate('count(//form)'));
        foreach (['billing_id' => '11', 'shipping_id' => '12', 'shipping_method' => 'tablerate_bestway',
            'payment_method' => 'checkmo'] as $name => $selected) {
            self::assertSame(1.0, $xpath->evaluate("count({$form}//select[@name='{$name}'])"));
            self::assertSame(
                $selected,
                $xpath->evaluate("string({$form}//select[@name='{$name}']/option[@selected]/@value)")
            );
            self::assertSame(0.0, $xpath->evaluate("count({$form}//input[@name='{$name}'])"));
        }
        self::assertSame(1.0, $xpath->evaluate(
            "count({$form}//input[@name='agreements[]' and @value='3' and @required])"
        ));
        self::assertSame('form-key', $xpath->evaluate("string({$form}//input[@name='form_key']/@value)"));
        self::assertSame('review-token', $xpath->evaluate("string({$form}//input[@name='token']/@value)"));
        self::assertSame(1.0, $xpath->evaluate(
            "count(({$form}//button[@type='submit'])[1][@formnovalidate and not(@formaction)])"
        ));
        self::assertSame(1.0, $xpath->evaluate(
            "count({$form}//button[@formaction='/requestquote/request/place' and not(@formnovalidate)])"
        ));
        self::assertSame(0.0, $xpath->evaluate('count(//script)'));
        self::assertStringContainsString(
            '<script>Sample label</script>',
            $xpath->evaluate("string({$form}//option[@value='12'])")
        );
    }

    public function testNoAddressOrMissingReviewTokenPreventsConfirmation(): void
    {
        $review = $this->review();
        $review['addresses'] = [];
        $xpath = $this->render($review);
        self::assertSame(0.0, $xpath->evaluate('count(//form)'));
        self::assertSame(1.0, $xpath->evaluate("count(//a[@href='/customer/address/new'])"));

        $review = $this->review();
        $review['token'] = '';
        $xpath = $this->render($review);
        self::assertSame(1.0, $xpath->evaluate('count(//button[@formnovalidate])'));
        self::assertSame(0.0, $xpath->evaluate('count(//button[@formaction])'));
    }

    public function testVirtualCheckoutUsesBillingAndAnAlreadyAcceptedOfferOnlyPlacesTheOrder(): void
    {
        $review = $this->review();
        $review['virtual'] = true;
        $review['request']['status'] = 'accepted';
        $xpath = $this->render($review);
        self::assertSame(0.0, $xpath->evaluate('count(//select[starts-with(@name, "shipping_")])'));
        self::assertSame('Place Order', $xpath->evaluate('normalize-space(//button[@formaction])'));
    }

    private function render(array $review): DOMXPath
    {
        $block = $this->createPartialMock(QuotePage::class, ['getUrl', 'getBlockHtml', 'checkoutAmount']);
        $block->method('checkoutAmount')->willReturnCallback(static fn (string $amount): string => $amount);
        $block->method('getUrl')->willReturnCallback(static fn (string $route): string => '/' . $route);
        $block->method('getBlockHtml')->with('formkey')->willReturn(
            '<input type="hidden" name="form_key" value="form-key">'
        );
        $block->setData('checkout_review', $review);
        $escaper = new Escaper();
        (new ReflectionProperty(Escaper::class, 'escaper'))->setValue($escaper, new ZendEscaper());
        (new ReflectionProperty(Escaper::class, 'translateInline'))->setValue(
            $escaper,
            $this->createStub(InlineInterface::class)
        );
        ob_start();
        try {
            require dirname(__DIR__, 2) . '/view/frontend/templates/buyer/checkout.phtml';
            $html = (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $document = new DOMDocument();
        $document->loadHTML('<meta charset="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        return new DOMXPath($document);
    }

    private function review(): array
    {
        return [
            'request' => [
                'request_id' => '8',
                'version' => '2',
                'status' => 'offered',
                'currency' => 'EUR',
                'items' => [],
            ],
            'addresses' => [11 => 'Rue des Tilleuls, Lyon', 12 => '<script>Sample label</script>'],
            'virtual' => false,
            'shipping_methods' => ['tablerate_bestway' => 'Tracked delivery'],
            'payment_methods' => ['checkmo' => 'Check / Money order'],
            'choices' => ['billing_id' => 11, 'shipping_id' => 12, 'shipping_method' => 'tablerate_bestway',
                'payment_method' => 'checkmo'],
            'totals' => ['subtotal' => '20.00', 'shipping' => '4.00', 'tax' => '2.00', 'grand_total' => '26.00'],
            'agreements' => [3 => ['label' => 'I accept the terms', 'content' => 'Sample terms.', 'required' => true]],
            'token' => 'review-token',
            'notice' => '',
        ];
    }
}
