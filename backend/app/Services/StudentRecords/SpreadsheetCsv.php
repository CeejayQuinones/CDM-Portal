<?php

namespace App\Services\StudentRecords;

/** Cleans CSV rows the way Excel and Access on Windows actually save them. */
final class SpreadsheetCsv
{
    /**
     * Excel's plain "CSV (Comma delimited)" and Access exports use Windows-1252, not UTF-8,
     * so names such as Peña arrive as invalid UTF-8. Valid UTF-8 cells are left unchanged.
     *
     * @param  list<string|null>  $values
     * @return list<string>
     */
    public static function utf8(array $values): array
    {
        return array_map(function (?string $value): string {
            $value = (string) $value;

            return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
        }, $values);
    }

    /**
     * Excel keeps rows that were cleared as lines of commas; they are not records.
     *
     * @param  list<string|null>|false  $values
     */
    public static function isBlank(array|false $values): bool
    {
        if ($values === false) {
            return false;
        }

        return collect($values)->every(fn (?string $value): bool => trim((string) $value) === '');
    }
}
