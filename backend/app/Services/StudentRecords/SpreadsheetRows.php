<?php

namespace App\Services\StudentRecords;

use DOMNode;
use Generator;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use XMLReader;
use ZipArchive;

/**
 * Reads the first sheet of an Excel workbook or a CSV file as rows of UTF-8 text, so every
 * importer treats an Access table exported to Excel exactly like the same table exported to CSV.
 */
final class SpreadsheetRows
{
    public const EXTENSIONS = ['csv', 'txt', 'xlsx'];

    /** @return Generator<int, list<string>> one-based source row number => cell text */
    public static function read(string $path, string $extension): Generator
    {
        $extension = strtolower($extension);
        if (! in_array($extension, self::EXTENSIONS, true)) {
            throw new InvalidArgumentException('Upload an Excel workbook (.xlsx) or a CSV file.');
        }

        return $extension === 'xlsx' ? self::workbook($path) : self::csv($path);
    }

    /** An Excel date cell arrives as its day number (5 digits: 1927-2173); a bare year such as 2015 is not a date. */
    public static function serialDate(string $value): ?string
    {
        if (! preg_match('/^\d{5}(\.\d+)?$/', $value)) {
            return null;
        }

        return Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
    }

    private static function csv(string $path): Generator
    {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new InvalidArgumentException('The CSV file could not be opened.');
        }
        try {
            $rowNo = 0;
            while (($values = fgetcsv($stream, null, ',', '"', '')) !== false) {
                $rowNo++;
                if ($rowNo === 1 && isset($values[0])) {
                    $values[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $values[0]);
                }
                yield $rowNo => SpreadsheetCsv::utf8($values);
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * Streams the first worksheet straight from the .xlsx package, one row at a time, so memory
     * stays flat however many rows the export has (loading the whole workbook needs ~5 MB per
     * 1,000 rows). Cells hold their stored values: dates arrive as Excel day numbers.
     */
    private static function workbook(string $path): Generator
    {
        $unreadable = 'The Excel file could not be read. Save it again as an Excel Workbook (.xlsx).';
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new InvalidArgumentException($unreadable);
        }
        try {
            $sheet = self::firstSheet($zip) ?? throw new InvalidArgumentException($unreadable);
            $strings = self::sharedStrings($zip);
        } finally {
            $zip->close();
        }

        $xml = new XMLReader;
        if (! @$xml->open('zip://'.$path.'#'.$sheet, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new InvalidArgumentException($unreadable);
        }
        try {
            $previous = 0;
            $width = null;
            $cells = null;
            $rowNo = 0;
            while (@$xml->read()) {
                if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'row') {
                    $rowNo = (int) ($xml->getAttribute('r') ?: $rowNo + 1);
                    $cells = [];
                    if (! $xml->isEmptyElement) {
                        continue;
                    }
                } elseif ($cells !== null && $xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'c') {
                    $reference = (string) $xml->getAttribute('r');
                    $column = $reference !== '' ? self::columnIndex($reference) : count($cells);
                    $cells[$column] = self::cellValue($xml->expand(), (string) $xml->getAttribute('t'), $strings);

                    continue;
                } elseif (! ($cells !== null && $xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'row')) {
                    continue;
                }
                // A completed row: keep Excel's row numbers by yielding the blank rows in between.
                for ($gap = $previous + 1; $gap < $rowNo; $gap++) {
                    yield $gap => array_fill(0, $width ?? 0, '');
                }
                $last = $cells === [] ? -1 : max(array_keys(array_filter($cells, fn (string $value): bool => $value !== '')) ?: [-1]);
                if ($width === null && $last >= 0) {
                    $width = $last + 1; // the header row fixes the width of every later row
                }
                $length = max($width ?? 0, $last + 1);
                $row = array_fill(0, $length, '');
                foreach ($cells as $index => $value) {
                    if ($index < $length) {
                        $row[$index] = $value;
                    }
                }
                yield $rowNo => $row;
                $previous = $rowNo;
                $cells = null;
            }
        } finally {
            $xml->close();
        }
    }

    /** Path of the first worksheet inside the package, following the workbook relationships. */
    private static function firstSheet(ZipArchive $zip): ?string
    {
        $workbook = $zip->getFromName('xl/workbook.xml');
        $relations = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($workbook === false || $relations === false) {
            return $zip->locateName('xl/worksheets/sheet1.xml') !== false ? 'xl/worksheets/sheet1.xml' : null;
        }
        $book = simplexml_load_string($workbook, options: LIBXML_NONET);
        $rels = simplexml_load_string($relations, options: LIBXML_NONET);
        $sheet = $book ? ($book->xpath('//*[local-name()="sheet"]')[0] ?? null) : null;
        if (! $sheet || ! $rels) {
            return null;
        }
        $id = (string) ($sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] ?? '');
        foreach ($rels->xpath('//*[local-name()="Relationship"]') as $relation) {
            if ((string) $relation['Id'] === $id) {
                $target = (string) $relation['Target'];

                return str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function sharedStrings(ZipArchive $zip): array
    {
        $index = $zip->locateName('xl/sharedStrings.xml');
        if ($index === false) {
            return [];
        }
        $stream = $zip->getStream('xl/sharedStrings.xml');
        $xml = new XMLReader;
        $xml->XML((string) stream_get_contents($stream), null, LIBXML_NONET | LIBXML_COMPACT);
        fclose($stream);
        $strings = [];
        while (@$xml->read()) {
            if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'si') {
                $strings[] = self::text($xml->expand());
            }
        }
        $xml->close();

        return $strings;
    }

    /** @param  list<string>  $strings */
    private static function cellValue(DOMNode|false $cell, string $type, array $strings): string
    {
        if (! $cell) {
            return '';
        }
        $value = null;
        foreach ($cell->childNodes as $child) {
            if ($child->localName === 'v') {
                $value = $child->textContent;
            } elseif ($child->localName === 'is') {
                return SpreadsheetCsv::utf8([self::text($child)])[0];
            }
        }
        if ($value === null) {
            return '';
        }

        return match ($type) {
            's' => SpreadsheetCsv::utf8([$strings[(int) $value] ?? ''])[0],
            'b' => $value === '1' ? 'TRUE' : 'FALSE',
            'e' => '',
            'str', 'd', 'inlineStr' => SpreadsheetCsv::utf8([$value])[0],
            default => is_numeric($value) ? self::cellText(preg_match('/^-?\d{1,15}$/', $value) ? (int) $value : (float) $value) : $value,
        };
    }

    /** Text of a string item, without phonetic guide runs. */
    private static function text(DOMNode|false $node): string
    {
        if (! $node) {
            return '';
        }
        $text = '';
        foreach ($node->childNodes as $child) {
            if ($child->localName === 't') {
                $text .= $child->textContent;
            } elseif ($child->localName === 'r') {
                $text .= self::text($child);
            }
        }

        return $text;
    }

    private static function columnIndex(string $reference): int
    {
        $letters = strtoupper((string) preg_replace('/\d+/', '', $reference));
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }

    private static function cellText(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'TRUE' : 'FALSE',
            is_int($value) => (string) $value,
            is_float($value) && floor($value) === $value && abs($value) < 1e15 => (string) (int) $value,
            is_float($value) => rtrim(rtrim(sprintf('%.10F', $value), '0'), '.'),
            default => SpreadsheetCsv::utf8([(string) $value])[0],
        };
    }
}
