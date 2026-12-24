<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Write identifier columns as explicit Excel text so long numeric IDs are not corrupted.
 */
final class SpreadsheetIdentifierCells
{
    public static function setText(Worksheet $sheet, string $coordinate, mixed $value): void
    {
        $text = trim((string) $value);
        $cell = $sheet->getCell($coordinate);
        $cell->setValueExplicit($text, DataType::TYPE_STRING);
        $cell->getStyle()->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
    }

    /**
     * Values that Excel would parse as floats when opening a CSV file.
     */
    public static function csvExcelSafeIdentifier(mixed $value): string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return '';
        }

        if (ctype_digit($text) && strlen($text) > 15) {
            return '="'.$text.'"';
        }

        return $text;
    }
}
