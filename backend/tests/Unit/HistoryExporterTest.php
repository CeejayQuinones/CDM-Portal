<?php

namespace Tests\Unit;

use App\Services\Exports\HistoryExporter;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class HistoryExporterTest extends TestCase
{
    private function table(iterable $rows): array
    {
        return [['title' => 'Requests', 'headers' => ['ID', 'Name', 'Remark'], 'rows' => $rows]];
    }

    public function test_csv_keeps_rows_and_neutralizes_spreadsheet_formulas(): void
    {
        $response = app(HistoryExporter::class)->download('csv', 'Request History', 'request-history', ['Search' => 'Cruz'], $this->table([
            [1, 'Juan Cruz', '=HYPERLINK("http://evil")'],
            [2, 'Ana Cruz', null],
        ]));

        $csv = $response->getContent();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertMatchesRegularExpression('/attachment; filename="request-history-\d{8}-\d{6}\.csv"/', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('Search,Cruz', $csv);
        $this->assertStringContainsString('1,"Juan Cruz","\'=HYPERLINK', $csv);
        $this->assertStringContainsString('2,"Ana Cruz",', $csv);
        $this->assertSame('0', $response->headers->get('X-Export-Truncated'));
    }

    public function test_excel_writes_every_value_as_text_with_one_sheet_per_table(): void
    {
        $response = app(HistoryExporter::class)->download('xlsx', 'Student History', 'student-history', [], [
            ['title' => 'Enrolled Subjects', 'headers' => ['Code', 'Grade'], 'rows' => [['IT101', '=1+1']]],
            ['title' => 'Record Activity', 'headers' => ['Date'], 'rows' => []],
        ]);

        $path = tempnam(sys_get_temp_dir(), 'history-test-');
        file_put_contents($path, $response->getContent());
        $book = IOFactory::load($path);
        unlink($path);
        $this->assertSame(['Enrolled Subjects', 'Record Activity'], $book->getSheetNames());
        $values = $book->getSheet(0)->toArray(null, false, false);
        $this->assertContains(['IT101', '=1+1'], $values);
        $this->assertFalse($book->getSheet(0)->getCell('B5')->isFormula());
    }

    public function test_pdf_is_capped_and_says_so(): void
    {
        $rows = (function () {
            for ($i = 1; $i <= HistoryExporter::ROW_LIMITS['pdf'] + 5; $i++) {
                yield [$i, 'Student '.$i, ''];
            }
        })();
        $response = app(HistoryExporter::class)->download('pdf', 'Request History', 'request-history', [], $this->table($rows));

        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertSame((string) HistoryExporter::ROW_LIMITS['pdf'], $response->headers->get('X-Export-Truncated'));
    }
}
