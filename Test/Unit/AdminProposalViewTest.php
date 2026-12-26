<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Test\Unit;

use KramKit\RequestQuote\Block\Adminhtml\Request\Detail;
use KramKit\RequestQuote\ViewModel\Targets;
use Magento\Framework\Escaper;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[AllowMockObjectsWithoutExpectations]
class AdminProposalViewTest extends TestCase
{
    public function testRendersCounterPricesAndEscapesThePlainTextInTheProposalAndHistory(): void
    {
        $html = $this->render(['offer']);
        self::assertStringContainsString('value="copy_targets"', $html);
        self::assertStringContainsString('value="copy_counter_prices"', $html);
        self::assertStringContainsString('value="preview_reply_template"', $html);
        self::assertStringContainsString('name="append_reply_template"', $html);
        self::assertStringContainsString('Unit price 3.1250', $html);
        self::assertStringContainsString('Buyer counteroffer for revision 3', html_entity_decode($html));
        self::assertStringContainsString('&lt;b&gt;Précision&lt;/b&gt;', $html);
        self::assertStringContainsString('&lt;i&gt;Merci&lt;/i&gt;', $html);
        self::assertStringNotContainsString('<b>Précision</b>', $html);
        self::assertStringNotContainsString('<i>Merci</i>', $html);
    }

    public function testReadOnlyViewShowsCounterHistoryWithoutProposalControls(): void
    {
        $html = $this->render([]);
        self::assertStringContainsString('Unit price 3.1250', $html);
        self::assertStringContainsString('Buyer counteroffer for revision 3', html_entity_decode($html));
        self::assertStringNotContainsString('value="apply_margin_floor"', $html);
        self::assertStringNotContainsString('value="copy_counter_prices"', $html);
        self::assertStringNotContainsString('value="preview_reply_template"', $html);
    }

    private function render(array $actions): string
    {
        $block = $this->createPartialMock(Detail::class, [
            'getAvailableActions',
            'getFormKey',
            'getNextStep',
            'getUrl',
            'isReviewEnabled',
        ]);
        $block->method('getAvailableActions')->willReturn($actions);
        $block->method('getFormKey')->willReturn('form-key');
        $block->method('getNextStep')->willReturn(__('Needs seller review'));
        $block->method('getUrl')->willReturn('/admin/quote');
        $block->method('isReviewEnabled')->willReturn(true);
        $block->setData('quote_request', [
            'request_id' => 21,
            'store_id' => 2,
            'version' => 3,
            'status' => 'countered',
            'currency' => 'EUR',
            'created_at' => '2026-10-20 11:25:00',
            'updated_at' => '2026-10-20 11:30:00',
            'expires_at' => null,
            'subtotal' => '8.00',
            'customer_email' => 'buyer@example.test',
            'items' => [[
                'item_id' => 11,
                'name' => 'Workshop apron',
                'sku' => 'APRON',
                'qty' => '2',
                'options' => '',
                'target_price' => '3.00',
                'unit_price' => '4.00',
                'row_total' => '8.00',
                'counter_price' => '3.1250',
                'counter_note' => '<b>Précision</b>',
            ]],
            'history' => [[
                'version' => 3,
                'action' => 'counter',
                'actor_type' => 'buyer',
                'actor_id' => 8,
                'created_at' => '2026-10-20 11:30:00',
                'expires_at' => null,
                'message' => '',
                'prices' => [],
                'counter_lines' => [11 => ['unit_price' => '3.1250', 'note' => '<b>Précision</b>']],
            ]],
        ]);
        $block->setData('targets', new Targets());
        $block->setData('reply_templates', [1 => __('Template 1: %1', '<i>Merci</i>')]);
        $block->setData('review_draft', ['action' => 'offer', 'message' => '<i>Merci</i>']);
        $escaper = new Escaper();
        (new ReflectionProperty(Escaper::class, 'escaper'))->setValue($escaper, new ZendEscaper());
        (new ReflectionProperty(Escaper::class, 'translateInline'))->setValue($escaper, $this->createStub(InlineInterface::class));
        ob_start();
        try {
            require dirname(__DIR__, 2) . '/view/adminhtml/templates/request/detail.phtml';
            return (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
