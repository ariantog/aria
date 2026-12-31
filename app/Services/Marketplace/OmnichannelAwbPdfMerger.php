<?php

namespace App\Services\Marketplace;

use App\Services\Marketplace\Support\AwbMergeFpdi;
use App\Services\Marketplace\Support\OmnichannelAwbUnduhException;
use Illuminate\Support\Facades\Log;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

/**
 * Channel-agnostic merge of stored marketplace AWB PDF bytes (Shopee, TikTok, Tokopedia).
 */
class OmnichannelAwbPdfMerger
{
    /**
     * Merge stored labels in the given order. Orders whose stored file is byte-identical share one
     * multi-page batch file from Minta AWB, so that file is added once, at its first position.
     *
     * A label that FPDI cannot read is returned in `separate` instead of failing the whole selection.
     * When setasign/fpdi or setasign/fpdf is not installed on the server, every label is.
     *
     * @param  list<array{storage_channel: string, order_ref: string, pdf: string}>  $labels
     * @return array{merged: string|null, separate: list<array{order_refs: list<string>, pdf: string}>, library_missing: bool}
     */
    public function merge(array $labels): array
    {
        $groups = [];
        foreach ($labels as $label) {
            $groups[md5($label['pdf'])][] = $label;
        }

        if (! $this->pdfLibraryInstalled()) {
            Log::error('Omnichannel AWB merge skipped: setasign/fpdi or setasign/fpdf is not installed. Run composer install.');

            return [
                'merged' => null,
                'separate' => array_map($this->separateLabel(...), array_values($groups)),
                'library_missing' => true,
            ];
        }

        $out = $this->newDocument();
        $mergedPages = 0;
        $separate = [];
        $duplicated = [];

        foreach ($groups as $group) {
            try {
                // Render alone first: a broken file must not leave half its pages in the merged PDF.
                $probe = $this->newDocument();
                $pageCount = $this->appendPages($probe, $group[0]['pdf']);
                $probe->Output('S');
            } catch (\Throwable $e) {
                $this->logUnreadable($group, $e);
                $separate[] = $this->separateLabel($group);

                continue;
            }

            if ($pageCount < count($group)) {
                array_push($duplicated, ...$group);

                continue;
            }

            $mergedPages += $this->appendPages($out, $group[0]['pdf']);
        }

        if ($duplicated !== []) {
            throw new OmnichannelAwbUnduhException(
                'AWB tersimpan sama untuk beberapa order: '.implode(', ', array_column($duplicated, 'order_ref'))
                .' — ulangi Minta AWB untuk order tersebut.',
                $duplicated,
            );
        }

        return [
            'merged' => $mergedPages > 0 ? $out->Output('S') : null,
            'separate' => $separate,
            'library_missing' => false,
        ];
    }

    protected function pdfLibraryInstalled(): bool
    {
        return class_exists(\FPDF::class) && class_exists(Fpdi::class);
    }

    /**
     * @param  list<array{storage_channel: string, order_ref: string, pdf: string}>  $group
     * @return array{order_refs: list<string>, pdf: string}
     */
    private function separateLabel(array $group): array
    {
        return ['order_refs' => array_column($group, 'order_ref'), 'pdf' => $group[0]['pdf']];
    }

    private function newDocument(): AwbMergeFpdi
    {
        $document = new AwbMergeFpdi('P', 'mm');
        $document->SetAutoPageBreak(false);

        return $document;
    }

    private function appendPages(AwbMergeFpdi $out, string $pdf): int
    {
        $pageCount = $out->setSourceFile(StreamReader::createByString($pdf));
        if ($pageCount < 1) {
            throw new \RuntimeException('PDF has no pages.');
        }

        for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
            $template = $out->importPage($pageNo);
            $size = $out->getTemplateSize($template);
            $out->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $out->useImportedPage($template, 0, 0, $size['width'], $size['height']);
        }

        return $pageCount;
    }

    /**
     * @param  list<array{storage_channel: string, order_ref: string, pdf: string}>  $group
     */
    private function logUnreadable(array $group, \Throwable $e): void
    {
        Log::warning('Omnichannel AWB PDF cannot be merged', [
            'channel' => $group[0]['storage_channel'],
            'order_refs' => array_column($group, 'order_ref'),
            'bytes' => strlen($group[0]['pdf']),
            'header' => substr($group[0]['pdf'], 0, 8),
            'exception' => $e::class,
            'message' => $e->getMessage(),
        ]);
    }
}
