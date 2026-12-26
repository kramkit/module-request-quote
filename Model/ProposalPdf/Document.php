<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\ProposalPdf;

use KramKit\RequestQuote\Model\PrintableOffer;
use Magento\Framework\Phrase;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\TemplateEngine\Php;

class Document
{
    public function __construct(private readonly Php $engine, private readonly Template $block)
    {
    }

    public function html(array $offer): string
    {
        [$status, $statusDetail] = PrintableOffer::statusPresentation($offer);
        return $this->engine->render($this->block, dirname(__DIR__, 2) . '/view/base/templates/proposal-pdf.phtml', [
            'document' => $this,
            'offer' => $offer,
            'currency' => $offer['currency'],
            'status' => $status,
            'statusDetail' => $statusDetail,
        ]);
    }

    public function footer(array $offer): string
    {
        $reference = $this->text(__('Request #%1 · Version %2', $offer['request_id'], $offer['version']));
        $page = $this->text(__('Page %1 of %2', '{PAGENO}', '{nbpg}'));
        return '<table style="width:100%;border-top:1px solid #d8e3ee;color:#51647a;font-size:8pt">'
            . '<tr><td style="padding-top:2mm">' . $reference . '</td>'
            . '<td style="padding-top:2mm;text-align:right">' . $page . '</td></tr></table>';
    }

    public function text(string|Phrase $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function multiline(string|Phrase $value): string
    {
        $value = mb_scrub((string)$value, 'UTF-8');
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        // mPDF honors zero-width spaces when sizing and breaking long words inside a table cell.
        $value = preg_replace('/(?:(?!\s)\X){22}(?=\S)/u', "$0\u{200B}", $value);
        return nl2br($this->text($value), false);
    }

    public function optionFragments(string $value): array
    {
        // A table row must fit on a page. Keep large option descriptions in separate continuation rows.
        $lines = preg_split('/\R/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $fragments = [];
        foreach ($lines as $line) {
            preg_match_all('/\X{1,280}/u', $line, $parts);
            array_push($fragments, ...$parts[0]);
        }
        return array_map(static fn(array $lines): string => implode("\n", $lines), array_chunk($fragments, 4));
    }
}
