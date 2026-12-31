<?php

namespace App\Services\Marketplace\Support;

use setasign\Fpdi\PdfParser\Filter\Flate;
use setasign\Fpdi\PdfParser\PdfParserException;
use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfNumeric;
use setasign\Fpdi\PdfParser\Type\PdfStream;

/**
 * Decodes cross-reference and object streams, including PNG predictors (not in the free FPDI parser).
 */
class AwbPdfStreamDecoder
{
    public static function decode(PdfStream $stream): string
    {
        $data = (string) $stream->getStream();
        $params = PdfDictionary::get($stream->value, 'DecodeParms');
        $params = $params instanceof PdfArray ? $params->value : [$params];

        foreach ($stream->getFilters() as $index => $filter) {
            if (! $filter instanceof PdfName || ! in_array($filter->value, ['FlateDecode', 'Fl'], true)) {
                throw new PdfParserException('Unsupported filter on cross-reference or object stream.');
            }

            $data = (new Flate)->decode($data);

            $param = $params[$index] ?? null;
            if ($param instanceof PdfDictionary) {
                $data = self::undoPredictor(
                    $data,
                    self::intParam($param, 'Predictor', 1),
                    self::intParam($param, 'Colors', 1),
                    self::intParam($param, 'BitsPerComponent', 8),
                    self::intParam($param, 'Columns', 1),
                );
            }
        }

        return $data;
    }

    private static function intParam(PdfDictionary $params, string $key, int $default): int
    {
        return (int) PdfNumeric::ensure(PdfDictionary::get($params, $key, PdfNumeric::create($default)))->value;
    }

    private static function undoPredictor(string $data, int $predictor, int $colors, int $bits, int $columns): string
    {
        if ($predictor === 1) {
            return $data;
        }
        if ($predictor < 10) {
            throw new PdfParserException('Unsupported predictor on cross-reference or object stream.');
        }

        $bytesPerPixel = max(1, intdiv($colors * $bits + 7, 8));
        $rowLength = intdiv($colors * $bits * $columns + 7, 8);
        $previous = array_fill(0, $rowLength, 0);
        $output = '';

        foreach (str_split($data, $rowLength + 1) as $line) {
            $filter = ord($line[0]);
            $row = array_pad(array_values(unpack('C*', substr($line, 1)) ?: []), $rowLength, 0);

            for ($i = 0; $i < $rowLength; $i++) {
                $left = $i >= $bytesPerPixel ? $row[$i - $bytesPerPixel] : 0;
                $up = $previous[$i];
                $upLeft = $i >= $bytesPerPixel ? $previous[$i - $bytesPerPixel] : 0;

                $row[$i] = ($row[$i] + match ($filter) {
                    0 => 0,
                    1 => $left,
                    2 => $up,
                    3 => intdiv($left + $up, 2),
                    4 => self::paeth($left, $up, $upLeft),
                    default => throw new PdfParserException('Unsupported PNG filter type '.$filter.'.'),
                }) & 0xFF;
            }

            $output .= pack('C*', ...$row);
            $previous = $row;
        }

        return $output;
    }

    private static function paeth(int $left, int $up, int $upLeft): int
    {
        $estimate = $left + $up - $upLeft;
        $distanceLeft = abs($estimate - $left);
        $distanceUp = abs($estimate - $up);
        $distanceUpLeft = abs($estimate - $upLeft);

        if ($distanceLeft <= $distanceUp && $distanceLeft <= $distanceUpLeft) {
            return $left;
        }

        return $distanceUp <= $distanceUpLeft ? $up : $upLeft;
    }
}
