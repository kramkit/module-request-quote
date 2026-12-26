<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\ProposalPdf;

use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;

class Download
{
    public function __construct(
        private readonly Renderer $renderer,
        private readonly ResultFactory $results
    ) {
    }

    /** @param array $offer An exact seller revision from an authorized printable proposal. */
    public function create(array $offer): ?Raw
    {
        $pdf = $this->renderer->render($offer);
        if ($pdf === null) {
            return null;
        }

        $filename = sprintf('quote-proposal-%d-v%d.pdf', $offer['request_id'], $offer['version']);
        /** @var Raw $result */
        $result = $this->results->create(ResultFactory::TYPE_RAW);
        return $result->setContents($pdf)
            ->setHeader('Content-Type', 'application/pdf', true)
            ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"', true)
            ->setHeader('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0', true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true)
            ->setHeader('X-Robots-Tag', 'noindex, nofollow', true)
            ->setHeader('Referrer-Policy', 'same-origin', true);
    }
}
