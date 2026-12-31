<?php

namespace App\Services\Marketplace\Support;

use setasign\Fpdi\PdfParser\PdfParser;

class AwbPdfParser extends PdfParser
{
    public function getCrossReference()
    {
        if ($this->xref === null) {
            $this->xref = new AwbPdfCrossReference($this, $this->resolveFileHeader());
        }

        return $this->xref;
    }
}
