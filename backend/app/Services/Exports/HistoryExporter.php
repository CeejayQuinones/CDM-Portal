<?php

namespace App\Services\Exports;

use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns any history list into a PDF, Excel or CSV download.
 *
 * Each module builds its own rows from the same filtered query its screen uses, so an export
 * never shows more than the person could already see. A history may hold several tables
 * (for example a student's enrollments and their record activity): Excel puts each on its own
 * sheet, PDF and CSV print them one after another.
 */
class HistoryExporter
{
    public const FORMATS = ['pdf', 'xlsx', 'csv'];

    /** Rows per table. A 500-row PDF builds in about 11 seconds; longer lists belong in Excel or CSV. */
    public const ROW_LIMITS = ['pdf' => 500, 'xlsx' => 20000, 'csv' => 50000];

    private const PDF_BLOCK_ROWS = 40;

    /** The portal stores times in UTC; people reading an export expect the school's local time. */
    public const TIMEZONE = 'Asia/Manila';

    /** A stored date-time shown in the school's local time ('' when empty). */
    public static function localTime(mixed $value, string $format = 'Y-m-d H:i'): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return Carbon::parse($value)->setTimezone(self::TIMEZONE)->format($format);
    }

    /**
     * @param  array<string, string|int|null>  $details  Lines printed under the title, e.g. filters applied.
     * @param  list<array{title: string, headers: list<string>, rows: iterable<array<int, mixed>>}>  $tables
     */
    public function download(string $format, string $title, string $filenameBase, array $details, array $tables, ?int $actorId = null): Response
    {
        if (! in_array($format, self::FORMATS, true)) {
            throw new InvalidArgumentException("Unsupported export format {$format}.");
        }
        $limit = self::ROW_LIMITS[$format];
        if ($format !== 'csv') {
            $this->allowLargerFile();
        }
        $prepared = [];
        $truncated = false;
        foreach ($tables as $table) {
            $rows = [];
            $more = false;
            foreach ($table['rows'] as $row) {
                if (count($rows) >= $limit) {
                    $more = true;
                    break;
                }
                $rows[] = array_map(fn ($value): string => $this->text($value), array_values($row));
            }
            $truncated = $truncated || $more;
            $prepared[] = ['title' => $table['title'], 'headers' => $table['headers'], 'rows' => $rows, 'more' => $more];
        }

        $details = array_filter(['Generated' => now(self::TIMEZONE)->format('Y-m-d H:i').' (Philippine time)', ...$details], fn ($value): bool => $value !== null && $value !== '');
        $filename = Str::slug($filenameBase).'-'.now(self::TIMEZONE)->format('Ymd-His').'.'.$format;
        Log::info('history_exported', [
            'user_id' => $actorId,
            'history' => Str::slug($filenameBase),
            'format' => $format,
            'rows' => array_sum(array_map(fn (array $table): int => count($table['rows']), $prepared)),
            'truncated' => $truncated,
        ]);

        $headers = [
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Export-Truncated' => $truncated ? (string) $limit : '0',
        ];

        return match ($format) {
            'csv' => response($this->csv($title, $details, $prepared, $limit), 200, ['Content-Type' => 'text/csv; charset=UTF-8', ...$headers]),
            'xlsx' => response($this->xlsx($title, $details, $prepared, $limit), 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', ...$headers]),
            'pdf' => response($this->pdf($title, $details, $prepared, $limit), 200, ['Content-Type' => 'application/pdf', ...$headers]),
        };
    }

    private function csv(string $title, array $details, array $tables, int $limit): string
    {
        $out = fopen('php://temp', 'w+b');
        fwrite($out, "\xEF\xBB\xBF");
        $this->csvLine($out, ['Colegio de Montalban — '.$title]);
        foreach ($details as $label => $value) {
            $this->csvLine($out, [$label, $this->safe((string) $value)]);
        }
        foreach ($tables as $table) {
            $this->csvLine($out, []);
            if (count($tables) > 1) {
                $this->csvLine($out, [$table['title']]);
            }
            $this->csvLine($out, $table['headers']);
            foreach ($table['rows'] as $row) {
                $this->csvLine($out, array_map(fn (string $value): string => $this->safe($value), $row));
            }
            if ($table['more']) {
                $this->csvLine($out, [$this->limitNote($limit)]);
            }
        }
        rewind($out);
        $content = stream_get_contents($out);
        fclose($out);

        return $content;
    }

    /** Building a PDF or workbook needs more room than an ordinary request; raise the limits for this request only. */
    private function allowLargerFile(): void
    {
        $limit = ini_get('memory_limit');
        $bytes = static function (string $value): int {
            $number = (int) $value;

            return match (strtolower(substr(trim($value), -1))) {
                'g' => $number * 1024 ** 3,
                'm' => $number * 1024 ** 2,
                'k' => $number * 1024,
                default => $number,
            };
        };
        if ($limit !== false && $limit !== '-1' && $bytes($limit) < 512 * 1024 ** 2) {
            @ini_set('memory_limit', '512M');
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }
    }

    private function csvLine($out, array $fields): void
    {
        fputcsv($out, $fields, ',', '"', '');
    }

    private function xlsx(string $title, array $details, array $tables, int $limit): string
    {
        $binder = Cell::getValueBinder();
        Cell::setValueBinder(new StringValueBinder);
        try {
            return $this->buildXlsx($title, $details, $tables, $limit);
        } finally {
            Cell::setValueBinder($binder);
        }
    }

    private function buildXlsx(string $title, array $details, array $tables, int $limit): string
    {
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('Colegio de Montalban Registrar Office')->setTitle($title);
        $book->removeSheetByIndex(0);
        foreach ($tables as $index => $table) {
            $sheet = $book->createSheet();
            $name = trim((string) preg_replace('/[\\\\\/?*\[\]:]/', ' ', $table['title'])) ?: 'Sheet '.($index + 1);
            $sheet->setTitle(mb_substr($name, 0, 31));
            $row = 1;
            $this->put($sheet, 1, $row++, 'Colegio de Montalban — '.$title)->getStyle()->getFont()->setBold(true)->setSize(13);
            foreach ($details as $label => $value) {
                $this->put($sheet, 1, $row, (string) $label)->getStyle()->getFont()->setBold(true);
                $this->put($sheet, 2, $row++, (string) $value);
            }
            $row++;
            $headerRow = $row;
            foreach ($table['headers'] as $column => $header) {
                $this->put($sheet, $column + 1, $row, $header);
            }
            $last = Coordinate::stringFromColumnIndex(max(1, count($table['headers'])));
            $style = $sheet->getStyle("A{$headerRow}:{$last}{$headerRow}");
            $style->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
            $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF176B46');
            // Every value is written as text, so nothing in a record can run as a formula.
            foreach (array_chunk($table['rows'], 1000) as $chunk) {
                $sheet->fromArray($chunk, null, 'A'.($row + 1), true);
                $row += count($chunk);
            }
            if ($table['rows'] !== []) {
                $sheet->setAutoFilter("A{$headerRow}:{$last}{$row}");
            }
            if ($table['more']) {
                $this->put($sheet, 1, $row + 2, $this->limitNote($limit))->getStyle()->getFont()->setItalic(true);
            }
            $sheet->freezePane('A'.($headerRow + 1));
            // Measuring every cell (auto-size) is very slow on long lists; size columns from the text instead.
            foreach ($table['headers'] as $column => $header) {
                $widest = mb_strlen($header);
                foreach (array_slice($table['rows'], 0, 2000) as $values) {
                    $widest = max($widest, mb_strlen($values[$column] ?? ''));
                }
                $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column + 1))->setWidth(min(60, max(8, $widest + 2)));
            }
        }
        if ($book->getSheetCount() === 0) {
            $book->createSheet()->setTitle('History');
        }
        $book->setActiveSheetIndex(0);
        $path = tempnam(sys_get_temp_dir(), 'history-xlsx-');
        try {
            (new Xlsx($book))->save($path);

            return (string) file_get_contents($path);
        } finally {
            $book->disconnectWorksheets();
            @unlink($path);
        }
    }

    private function pdf(string $title, array $details, array $tables, int $limit): string
    {
        $e = fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $meta = collect($details)->map(fn ($value, $label): string => '<strong>'.$e((string) $label).':</strong> '.$e((string) $value))->implode('<br>');
        $widest = max(array_map(fn (array $table): int => count($table['headers']), $tables) ?: [1]);
        $body = '';
        foreach ($tables as $table) {
            if (count($tables) > 1) {
                $body .= '<h3>'.$e($table['title']).' ('.count($table['rows']).')</h3>';
            }
            $head = implode('', array_map(fn (string $header): string => '<th>'.$e($header).'</th>', $table['headers']));
            $line = fn (array $row, int $index): string => '<tr'.($index % 2 ? ' class="alt"' : '').'>'.implode('', array_map(fn (string $value): string => '<td>'.$e($value).'</td>', $row)).'</tr>';
            if ($table['rows'] === []) {
                $body .= '<table><thead><tr>'.$head.'</tr></thead><tbody><tr><td colspan="'.max(1, count($table['headers'])).'" class="empty">No records.</td></tr></tbody></table>';
            }
            // Dompdf slows down sharply on one long table; short consecutive tables render the same page much faster.
            foreach (array_chunk($table['rows'], self::PDF_BLOCK_ROWS, true) as $block) {
                $body .= '<table><thead><tr>'.$head.'</tr></thead><tbody>'.implode('', array_map($line, $block, array_keys($block))).'</tbody></table>';
            }
            if ($table['more']) {
                $body .= '<p class="note">'.$e($this->limitNote($limit)).'</p>';
            }
        }
        $html = '<!doctype html><html><head><meta charset="UTF-8"><style>@page{margin:34px 26px 44px}body{font-family:DejaVu Sans,sans-serif;color:#152d25;font-size:8.5px}h1,h2{text-align:center;margin:2px}h1{font-size:15px}h2{font-size:12px;color:#176b46}h3{font-size:10px;color:#176b46;margin:14px 0 5px}.meta{margin:10px 0 8px;line-height:1.5}table{width:100%;border-collapse:collapse}thead{display:table-header-group}th{background:#176b46;color:#fff}th,td{border:1px solid #b9c8c0;padding:3px 4px;text-align:left;vertical-align:top;word-wrap:break-word}tr.alt td{background:#f1f6f3}td:first-child{white-space:nowrap}.empty{text-align:center;color:#5c6b63}.note{font-style:italic;color:#5c6b63}</style></head><body>'
            .'<h1>Colegio de Montalban</h1><h2>'.$e($title).'</h2><div class="meta">'.$meta.'</div>'.$body.'</body></html>';
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('a4', $widest > 6 ? 'landscape' : 'portrait');
        $dompdf->render();
        $canvas = $dompdf->getCanvas();
        $canvas->page_text($canvas->get_width() - 96, $canvas->get_height() - 24, 'Page {PAGE_NUM} of {PAGE_COUNT}', null, 7, [0.3, 0.3, 0.3]);

        return (string) $dompdf->output();
    }

    /** Values are always written as text, so nothing in a record can run as a spreadsheet formula. */
    private function put($sheet, int $column, int $row, string $value)
    {
        $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($column).$row);
        $cell->setValueExplicit($value, DataType::TYPE_STRING);

        return $cell;
    }

    /** CSV opened in Excel would treat a leading = + - @ as a formula; prefix such values. */
    private function safe(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/u', $value) ? "'".$value : $value;
    }

    private function text(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'Yes' : 'No',
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i'),
            is_array($value) => implode(', ', array_map(fn ($item): string => $this->text($item), $value)),
            default => trim((string) $value),
        };
    }

    private function limitNote(int $limit): string
    {
        return 'Only the first '.number_format($limit).' rows are included. Narrow the filters, or export to Excel or CSV for longer lists.';
    }
}
