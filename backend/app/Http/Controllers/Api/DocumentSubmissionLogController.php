<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Exports\HistoryExporter;
use App\Services\StudentRecords\DocumentSubmissionLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class DocumentSubmissionLogController extends Controller
{
    public function __construct(private readonly DocumentSubmissionLog $log) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request);

        return response()->json([
            'success' => true,
            'data' => $this->log->paginate($filters, (int) ($filters['per_page'] ?? 25)),
            'summary' => $this->log->summary(),
            'document_types' => $this->log->documentTypes(),
        ]);
    }

    /** The same filtered submission history as a PDF, Excel or CSV file. */
    public function export(Request $request, HistoryExporter $exporter): Response
    {
        $format = $request->validate(['format' => ['required', Rule::in(HistoryExporter::FORMATS)]])['format'];
        $filters = $this->filters($request);
        $date = fn (?string $value): string => HistoryExporter::localTime($value);
        $label = fn (?string $value): string => ucfirst(str_replace('_', ' ', (string) $value));
        $sources = ['student' => 'Student upload', 'enrollment' => 'Enrollment upload', 'registrar' => 'Registrar upload', 'imported' => 'Imported'];

        return $exporter->download($format, 'Document Submissions', 'document-submissions', array_filter([
            'Status' => isset($filters['state']) ? $label($filters['state']) : null,
            'Source' => isset($filters['source']) ? ($sources[$filters['source']] ?? $filters['source']) : null,
            'Document type' => isset($filters['document_type_id']) ? collect($this->log->documentTypes())->firstWhere('id', (int) $filters['document_type_id'])['name'] ?? null : null,
            'From' => $filters['from'] ?? null,
            'To' => $filters['to'] ?? null,
            'Search' => $filters['search'] ?? null,
            'Order' => ($filters['sort'] ?? 'newest') === 'oldest' ? 'Oldest first' : 'Newest first',
        ]), [[
            'title' => 'Document Submissions',
            'headers' => ['Submitted', 'Student Name', 'Student Number', 'Applicant Number', 'Document', 'Version', 'Source', 'Status', 'Current Copy', 'Reviewed', 'Reviewed By', 'Review Remark'],
            'rows' => $this->log->rows($filters)->map(fn (array $row): array => [
                $date($row['submitted_at']), $row['student_name'], $row['student_number'], $row['applicant_number'], $row['document_name'],
                $row['version'], $sources[$row['source']] ?? $label($row['source']), $label($row['state']), $row['is_current'] ? 'Yes' : 'No',
                $date($row['reviewed_at']), $row['reviewed_by'], $row['review_remark'],
            ]),
        ]], $request->user()?->id);
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'state' => ['nullable', Rule::in(DocumentSubmissionLog::STATES)],
            'source' => ['nullable', Rule::in(DocumentSubmissionLog::SOURCES)],
            'document_type_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(['newest', 'oldest'])],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
    }
}
