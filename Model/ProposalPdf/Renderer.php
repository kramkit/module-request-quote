<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\ProposalPdf;

use Magento\Framework\Filesystem\Driver\File;
use Mpdf\AssetFetcher;
use Mpdf\Container\SimpleContainer;
use Mpdf\Exception\AssetFetchingException;
use Mpdf\Mpdf;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

class Renderer
{
    public function __construct(
        private readonly Document $document,
        private readonly File $files,
        private readonly LoggerInterface $logger
    ) {
    }

    public function render(array $offer): ?string
    {
        $directory = null;
        try {
            if (!class_exists(Mpdf::class)) {
                return null;
            }
            $path = sys_get_temp_dir() . '/proposal-' . bin2hex(random_bytes(12));
            if (!mkdir($path, 0700)) {
                throw new RuntimeException('Could not create a private PDF work directory.');
            }
            $directory = $path;

            $assets = new class extends AssetFetcher {
                public function __construct()
                {
                    // Neither a local content loader nor an HTTP client is needed for a text-only proposal.
                }

                public function fetchDataFromPath($path, $originalSrc = null): string
                {
                    throw new AssetFetchingException('Proposal documents do not load assets.');
                }
            };
            $pdf = new Mpdf([
                'mode' => 'utf-8',
                'format' => 'A4',
                'margin_left' => 15,
                'margin_right' => 15,
                'margin_top' => 15,
                'margin_bottom' => 19,
                'margin_footer' => 9,
                'tempDir' => $directory,
                'default_font' => 'dejavusans',
                'default_font_size' => 10,
                'autoScriptToLang' => true,
                'autoLangToFont' => true,
                'shrink_tables_to_fit' => 1,
                'whitelistStreamWrappers' => [],
            ], new SimpleContainer(['assetFetcher' => $assets]));
            $pdf->SetTitle((string)__('Quote Proposal #%1, Version %2', $offer['request_id'], $offer['version']));
            $pdf->SetHTMLFooter($this->document->footer($offer));
            $pdf->WriteHTML($this->document->html($offer));

            return $pdf->OutputBinaryData();
        } catch (Throwable $exception) {
            $this->logger->warning('Quote proposal PDF generation failed.', ['type' => $exception::class]);
            return null;
        } finally {
            if ($directory !== null) {
                try {
                    $this->files->deleteDirectory($directory);
                } catch (Throwable $exception) {
                    $this->logger->warning('Quote proposal PDF work directory cleanup failed.', [
                        'type' => $exception::class,
                    ]);
                }
            }
        }
    }
}
