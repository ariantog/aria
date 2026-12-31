<?php

namespace App\Services\Marketplace;

use Illuminate\Support\Facades\Log;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

/**
 * Channel-agnostic merge of stored marketplace AWB PDF bytes (Shopee, TikTok, Tokopedia).
 */
class OmnichannelAwbPdfMerger
{
    /**
     * @param  list<string>  $pdfBinaries
     */
    public function merge(array $pdfBinaries): string
    {
        $pdfBinaries = array_values(array_filter(
            $pdfBinaries,
            static fn (string $pdf) => $pdf !== '',
        ));
        if ($pdfBinaries === []) {
            throw new \RuntimeException('Gagal menggabungkan AWB — tidak ada file PDF.');
        }

        if (count($pdfBinaries) === 1) {
            return $pdfBinaries[0];
        }

        foreach ($pdfBinaries as $index => $binary) {
            if (! str_starts_with($binary, '%PDF')) {
                throw new \RuntimeException(
                    'Gagal menggabungkan AWB — file PDF ke-'.($index + 1).' tidak valid.',
                );
            }
        }

        try {
            $out = new Fpdi('P', 'mm');
            $out->SetAutoPageBreak(false);
            $pagesWritten = 0;

            foreach ($pdfBinaries as $binary) {
                $pageCount = $out->setSourceFile(StreamReader::createByString($binary));
                for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
                    $tpl = $out->importPage($pageNo);
                    $size = $out->getTemplateSize($tpl);
                    $orientation = $size['orientation'] ?? 'P';
                    $width = (float) $size['width'];
                    $height = (float) $size['height'];
                    $out->AddPage($orientation, [$width, $height]);
                    $out->useImportedPage($tpl, 0, 0, $width, $height);
                    $pagesWritten++;
                }
            }

            if ($pagesWritten < 1) {
                throw new \RuntimeException('Gagal menggabungkan AWB — tidak ada halaman yang dapat dibaca.');
            }

            $merged = $out->Output('S');
            if (! is_string($merged) || ! str_starts_with($merged, '%PDF')) {
                throw new \RuntimeException('Gagal menggabungkan AWB — output PDF tidak valid.');
            }

            return $merged;
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::warning('Omnichannel AWB PDF merge failed', [
                'pdf_count' => count($pdfBinaries),
                'message' => $e->getMessage(),
                'exception' => $e::class,
            ]);

            throw new \RuntimeException(
                'Gagal menggabungkan beberapa label AWB menjadi satu PDF. Coba unduh lagi atau pilih order lebih sedikit.',
                0,
                $e,
            );
        }
    }
}