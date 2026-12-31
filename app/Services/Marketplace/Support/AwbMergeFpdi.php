<?php

namespace App\Services\Marketplace\Support;

use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

/**
 * FPDI that can also import PDF 1.5+ files (cross-reference streams / object streams).
 *
 * The free FPDI parser rejects those files, which marketplaces do produce for AWB labels.
 */
class AwbMergeFpdi extends Fpdi
{
    protected function getPdfParserInstance(
        StreamReader $streamReader,
        #[\SensitiveParameter]
        array $parserParams = [],
    ) {
        return new AwbPdfParser($streamReader);
    }
}
