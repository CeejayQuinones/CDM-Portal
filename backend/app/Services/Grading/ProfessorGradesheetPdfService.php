<?php

namespace App\Services\Grading;

use App\Models\GradeSheet;
use App\Models\GradingScale;
use App\Models\User;
use App\Services\Exports\HistoryExporter;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The Professor's printable gradesheet: the same header as the Grade Entry page, then the
 * saved scores and the computed Midterm, Finals and Final Grade. Grades are computed here
 * from saved scores the same way the Grade Entry live preview does, so a sheet with
 * missing scores still prints (those students show "—").
 */
class ProfessorGradesheetPdfService
{
    public const PERIODS = ['midterm', 'finals', 'final'];

    /** Most classes one bundle PDF may hold; keeps a download to a few seconds. */
    public const BUNDLE_LIMIT = 40;

    public function __construct(private GradingService $grading, private GradingScaleService $scales) {}

    /** @return array{content: string, filename: string} */
    public function export(User $actor, GradeSheet $sheet, string $period): array
    {
        abort_unless(in_array($period, self::PERIODS, true), 422, 'A valid grading period is required.');
        $page = $this->sheetPage($actor, $sheet, $period);

        return [
            'content' => $this->render([$page], 'Gradesheet · '.$page['class']['subject_code'].' · '.$page['class']['section']),
            'filename' => $this->filename($page['rawProfessorName'], $page['class']).'.pdf',
        ];
    }

    /**
     * Several of the Professor's classes in one PDF (every class, or one institute's). Each class starts
     * on a new page with its own header, grading scale and signature lines. Every sheet must belong to
     * the Professor (readWorkspace refuses any other). Named PROFESSORNAME_LABEL_PERIOD, e.g.
     * JUAN_DELA_CRUZ_ICS_FINAL_GRADES.pdf.
     *
     * @param  array<int, int>  $sheetIds
     * @return array{content: string, filename: string, classes: int}
     */
    public function exportBundle(User $actor, array $sheetIds, string $period, string $label): array
    {
        abort_unless(in_array($period, self::PERIODS, true), 422, 'A valid grading period is required.');
        $ids = array_values(array_unique(array_map('intval', $sheetIds)));
        abort_if($ids === [], 422, 'Choose at least one class.');
        abort_if(count($ids) > self::BUNDLE_LIMIT, 422, 'Download at most '.self::BUNDLE_LIMIT.' classes at a time.');
        $sheets = GradeSheet::query()->whereIn('id', $ids)->get()->keyBy('id');
        abort_unless($sheets->count() === count($ids), 404, 'Grade sheet not found.');

        $pages = collect($ids)->map(fn (int $id) => $this->sheetPage($actor, $sheets[$id], $period))
            ->sortBy(fn (array $page) => sprintf('%s:%03d:%s:%s', $page['class']['program'], (int) $page['class']['year_level'], $page['class']['section'], $page['class']['subject_code']))
            ->values()->all();
        $periodPart = ['midterm' => 'MIDTERM', 'finals' => 'FINALS', 'final' => 'FINAL_GRADES'][$period];
        $name = implode('_', array_filter([$this->part($pages[0]['rawProfessorName']) ?: 'PROFESSOR', $this->part($label) ?: 'ALL_CLASSES', $periodPart]));

        return ['content' => $this->render($pages, 'Gradesheets · '.$label), 'filename' => $name.'.pdf', 'classes' => count($pages)];
    }

    /** Everything one class page needs: the header fields, assessment columns and computed results. */
    private function sheetPage(User $actor, GradeSheet $sheet, string $period): array
    {
        $workspace = $this->grading->readWorkspace($actor, $sheet);
        $class = $workspace['class'];
        $sheet = $workspace['sheet'];
        $sheet->loadMissing('professor.user.profile');
        $profile = $sheet->professor?->user?->profile;
        $professorName = trim(preg_replace('/\s+/', ' ', implode(' ', array_filter([$profile?->first_name, $profile?->middle_name, $profile?->last_name, $profile?->suffix]))));

        $assessments = $period === 'final' ? collect() : $this->orderedAssessments($sheet->assessments, $period);
        $policy = in_array($sheet->zero_score_policy, GradingWorkflowService::ZERO_POLICIES, true) ? $sheet->zero_score_policy : 'failed';
        $students = collect($workspace['roster'])->values()->map(function ($student, int $index) use ($sheet, $assessments, $policy) {
            $scores = [];
            foreach ($assessments as $assessment) {
                $score = $assessment->scores->firstWhere('enrollment_subject_id', $student->enrollment_subject_id);
                $scores[$assessment->id] = $score ? $this->number((float) $score->score) : '';
            }

            return [
                'number' => $index + 1,
                'student_number' => $student->student_number,
                'student_name' => trim($student->last_name.', '.$student->first_name.' '.($student->middle_name ?? '')),
                'scores' => $scores,
                'result' => $this->result($sheet, $student->enrollment_subject_id, $policy),
            ];
        })->all();

        return [
            'class' => $class,
            'rawProfessorName' => $professorName,
            'professor' => $professorName ?: '—',
            'period' => $period,
            'periodLabel' => ['midterm' => 'Midterm', 'finals' => 'Finals', 'final' => 'Final Grade'][$period],
            'groups' => $assessments->groupBy('category', true),
            'students' => $students,
            'sheetStatus' => ucfirst((string) $sheet->status),
        ];
    }

    /** @param  array<int, array<string, mixed>>  $pages */
    private function render(array $pages, string $title): string
    {
        $html = view('grading.professor-gradesheet-pdf', [
            'title' => $title,
            'pages' => $pages,
            'seal' => $this->sealDataUri(),
            'scaleRows' => $this->scaleRows(),
            'generatedAt' => HistoryExporter::localTime(now(), 'F j, Y g:i A'),
        ])->render();

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        // Always portrait A4 (bond paper), compact enough for about 40 students on one page.
        $dompdf->setPaper('a4', 'portrait');
        $dompdf->render();
        $canvas = $dompdf->getCanvas();
        $canvas->page_text($canvas->get_width() - 80, $canvas->get_height() - 18, 'Page {PAGE_NUM} of {PAGE_COUNT}', null, 7, [0.35, 0.4, 0.38]);

        return (string) $dompdf->output();
    }

    /** PROFESSORFULLNAME_COURSE_YEARSECTION, e.g. JUAN_SANTOS_DELA_CRUZ_BSIT_2A. */
    public function filename(string $professorName, array $class): string
    {
        $program = (string) ($class['program'] ?? '');
        $section = trim((string) ($class['section'] ?? ''));
        // Section names usually repeat the program ("BSIT-2A"); keep only the year-and-section part.
        if ($program !== '' && stripos($section, $program) === 0) {
            $section = ltrim(substr($section, strlen($program)), " -_.\t");
        }
        if ($section === '' || ! ctype_digit($section[0])) {
            $section = ($class['year_level'] ?? '').$section;
        }

        return implode('_', array_filter([$this->part($professorName) ?: 'PROFESSOR', $this->part($program), $this->part($section)])) ?: 'GRADESHEET';
    }

    /** Upper-case letters and digits joined by "_". Str::ascii first so Filipino names keep their letters (Peña -> PENA, not PE_A). */
    private function part(string $value): string
    {
        return trim((string) preg_replace('/[^A-Z0-9]+/', '_', strtoupper(Str::ascii($value))), '_');
    }

    private function orderedAssessments(Collection $assessments, string $period): Collection
    {
        $ordered = $assessments->where('period', $period)->where('status', 'active')->sortBy(fn ($row) => sprintf('%08d:%08d', $row->display_order, $row->id));

        // Columns of one category stay together, in the same category order as the website grade table
        // (GradingService::CATEGORIES first, matched without regard to case, then any other category).
        $rank = array_flip(array_map('strtolower', GradingService::CATEGORIES));
        $groups = $ordered->groupBy(fn ($row) => strtolower(trim((string) $row->category)));
        $keys = $groups->keys()->sortBy(fn ($key, $position) => sprintf('%04d:%04d', $rank[$key] ?? count($rank), $position));

        return $keys->flatMap(fn ($key) => $groups[$key])->values();
    }

    /** Midterm, Finals and Final Grade from saved scores, as the Grade Entry live preview computes them. */
    private function result(GradeSheet $sheet, int $enrollmentSubjectId, string $policy): array
    {
        $withPolicy = function (array $preview) use ($policy): array {
            if (! ($preview['zero'] ?? false) || $policy === 'normal') {
                return $preview;
            }

            return $policy === 'inc' ? ['value' => null, 'state' => 'inc', 'zero' => true] : [...$preview, 'failed' => true];
        };
        $midterm = $withPolicy($this->periodGrade($sheet, $enrollmentSubjectId, 'midterm'));
        $finals = $withPolicy($this->periodGrade($sheet, $enrollmentSubjectId, 'finals'));
        $zeroFailed = ($midterm['failed'] ?? false) || ($finals['failed'] ?? false);
        $final = ['value' => null, 'state' => 'pending'];
        $gradePoint = $zeroFailed ? '5.00' : null;
        $remarks = $zeroFailed ? 'FAILED' : null;

        if ($midterm['state'] === 'inc' || $finals['state'] === 'inc') {
            $final = ['value' => null, 'state' => 'inc'];
            [$gradePoint, $remarks] = [null, 'INC'];
        } elseif ($midterm['state'] === 'complete' && $finals['state'] === 'complete' && abs((float) $sheet->midterm_weight + (float) $sheet->finals_weight - 100) < 0.005) {
            $basis = (int) round(($this->scaled($midterm['value']) * $this->scaled($sheet->midterm_weight) + $this->scaled($finals['value']) * $this->scaled($sheet->finals_weight)) / 10000, 0, PHP_ROUND_HALF_UP);
            $final = ['value' => $basis / 100, 'state' => 'complete'];
            $scale = $this->scales->resolve($basis / 100);
            $gradePoint = $zeroFailed ? '5.00' : ($scale ? number_format((float) $scale['grade_point'], 2) : null);
            $remarks = $zeroFailed ? 'FAILED' : ($scale['remarks'] ?? null);
        }

        return [
            'midterm' => $this->display($midterm),
            'finals' => $this->display($finals),
            'final' => $this->display($final),
            'grade_point' => $gradePoint ?? '—',
            'remarks' => $remarks ?? ($final['state'] === 'complete' ? '—' : 'Pending'),
            'failed' => $zeroFailed || strtoupper((string) $remarks) === 'FAILED',
        ];
    }

    /** @return array{value: ?float, state: string, zero?: bool} */
    private function periodGrade(GradeSheet $sheet, int $enrollmentSubjectId, string $period): array
    {
        $active = $sheet->assessments->where('period', $period)->where('status', 'active');
        if ($active->isEmpty()) {
            return ['value' => null, 'state' => 'empty'];
        }
        $weights = $sheet->weights->where('period', $period)->where('status', 'active');
        if (abs($weights->sum(fn ($weight) => (float) $weight->weight_percentage) - 100) > 0.005) {
            return ['value' => null, 'state' => 'criteria'];
        }
        if ($active->contains(fn ($assessment) => ! $weights->contains(fn ($weight) => $weight->category === $assessment->category && (float) $weight->weight_percentage > 0))) {
            return ['value' => null, 'state' => 'unweighted'];
        }

        $basis = 0;
        $entered = 0;
        $missing = false;
        $zero = false;
        foreach ($weights as $weight) {
            $category = $active->where('category', $weight->category);
            if ($category->isEmpty() && (float) $weight->weight_percentage > 0) {
                $missing = true;
            }
            $possible = $category->sum(fn ($assessment) => $this->scaled($assessment->max_score));
            $earned = 0;
            foreach ($category as $assessment) {
                $score = $assessment->scores->firstWhere('enrollment_subject_id', $enrollmentSubjectId);
                if (! $score) {
                    $missing = true;

                    continue;
                }
                $entered++;
                $zero = $zero || (float) $score->score === 0.0;
                $earned += $this->scaled($score->score);
            }
            if ($possible) {
                $basis += (int) round($earned * $this->scaled($weight->weight_percentage) / $possible, 0, PHP_ROUND_HALF_UP);
            }
        }

        if (! $entered) {
            return ['value' => null, 'state' => 'empty'];
        }

        return ['value' => $basis / 100, 'state' => $missing ? 'partial' : 'complete', 'zero' => $zero];
    }

    private function display(array $preview): string
    {
        return match ($preview['state']) {
            'inc' => 'INC',
            'criteria' => 'Set criteria',
            'unweighted' => 'Set weight',
            default => $preview['value'] === null ? '—' : number_format((float) $preview['value'], 2),
        };
    }

    private function scaled(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /**
     * Active grading-scale ranges for the "Grading System" table, highest first. Consecutive rows
     * with the same remark share one merged Remarks cell (span on the first row, 0 on the rest).
     *
     * @return list<array{range: string, grade: string, remark: string, tone: string, span: int}>
     */
    private function scaleRows(): array
    {
        $whole = fn ($value) => floor((float) $value) == (float) $value ? (string) (int) $value : number_format((float) $value, 2);
        $rows = GradingScale::query()->where('is_active', true)->orderByDesc('min_percentage')->get()
            ->map(fn (GradingScale $scale) => [
                'range' => $whole($scale->min_percentage).' – '.$whole($scale->max_percentage),
                'grade' => number_format((float) $scale->grade_point, 2),
                'remark' => (string) $scale->remark,
                'tone' => match (true) {
                    str_contains(strtolower($scale->remark), 'pass') => 'passed',
                    str_contains(strtolower($scale->remark), 'inc') => 'inc',
                    str_contains(strtolower($scale->remark), 'fail') => 'failed',
                    default => 'other',
                },
                'span' => 1,
            ])->values()->all();
        for ($start = 0; $start < count($rows);) {
            $end = $start + 1;
            while ($end < count($rows) && strtolower($rows[$end]['remark']) === strtolower($rows[$start]['remark'])) {
                $rows[$end++]['span'] = 0;
            }
            $rows[$start]['span'] = $end - $start;
            $start = $end;
        }

        return $rows;
    }

    private function sealDataUri(): ?string
    {
        $path = realpath(resource_path('images/cdm-logo.png'));

        return $path && is_readable($path) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($path)) : null;
    }
}
