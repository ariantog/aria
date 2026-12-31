<?php

namespace App\Services\Marketplace\Support;

use setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException;
use setasign\Fpdi\PdfParser\CrossReference\ReaderInterface;
use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfNumeric;
use setasign\Fpdi\PdfParser\Type\PdfStream;

/**
 * Reads one cross-reference stream (ISO 32000-1, 7.5.8).
 */
class AwbXrefStreamReader implements ReaderInterface
{
    private PdfDictionary $trailer;

    /** @var array<int, int> object number => byte offset */
    private array $offsets = [];

    /** @var array<int, int> object number => object stream number */
    private array $compressed = [];

    public function __construct(PdfStream $stream)
    {
        $this->trailer = $stream->value;

        $widths = $this->intList('W', 3);
        $size = (int) PdfNumeric::ensure(PdfDictionary::get($this->trailer, 'Size'))->value;
        $index = isset($this->trailer->value['Index']) ? $this->intList('Index') : [0, $size];

        $data = AwbPdfStreamDecoder::decode($stream);
        $rowLength = array_sum($widths);
        if ($rowLength < 1) {
            throw new CrossReferenceException('Invalid cross-reference stream.', CrossReferenceException::INVALID_DATA);
        }

        $position = 0;
        foreach (array_chunk($index, 2) as $section) {
            [$first, $count] = [$section[0], $section[1] ?? 0];
            for ($i = 0; $i < $count && $position + $rowLength <= strlen($data); $i++, $position += $rowLength) {
                $type = $widths[0] === 0 ? 1 : $this->readInt($data, $position, $widths[0]);
                $value = $this->readInt($data, $position + $widths[0], $widths[1]);

                if ($type === 1) {
                    $this->offsets[$first + $i] = $value;
                } elseif ($type === 2) {
                    $this->compressed[$first + $i] = $value;
                }
            }
        }
    }

    public function getOffsetFor($objectNumber)
    {
        return $this->offsets[$objectNumber] ?? false;
    }

    public function getObjectStreamFor(int $objectNumber): ?int
    {
        return $this->compressed[$objectNumber] ?? null;
    }

    public function getTrailer()
    {
        return $this->trailer;
    }

    private function readInt(string $data, int $position, int $length): int
    {
        $value = 0;
        for ($i = 0; $i < $length; $i++) {
            $value = ($value << 8) | ord($data[$position + $i]);
        }

        return $value;
    }

    /**
     * @return list<int>
     */
    private function intList(string $key, ?int $size = null): array
    {
        $values = PdfArray::ensure(PdfDictionary::get($this->trailer, $key), $size)->value;

        return array_values(array_map(
            static fn ($value): int => (int) PdfNumeric::ensure($value)->value,
            $values,
        ));
    }
}
