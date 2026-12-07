<?php

namespace App\Services\Grading;

use App\Models\GradingScale;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GradingScaleService
{
    /** Grade points a scale row may use (1.00-3.00 in quarter steps, then 4.00 and 5.00). */
    public const GRADE_POINTS = ['1.00', '1.25', '1.50', '1.75', '2.00', '2.25', '2.50', '2.75', '3.00', '4.00', '5.00'];

    public const REMARKS = ['PASSED', 'FAILED'];

    /** The common Philippine college scale, offered as a starting point the Registrar can edit. */
    public const STANDARD = [
        ['min_percentage' => 98, 'max_percentage' => 100, 'grade_point' => '1.00', 'remark' => 'PASSED'],
        ['min_percentage' => 96, 'max_percentage' => 97, 'grade_point' => '1.25', 'remark' => 'PASSED'],
        ['min_percentage' => 93, 'max_percentage' => 95, 'grade_point' => '1.50', 'remark' => 'PASSED'],
        ['min_percentage' => 90, 'max_percentage' => 92, 'grade_point' => '1.75', 'remark' => 'PASSED'],
        ['min_percentage' => 87, 'max_percentage' => 89, 'grade_point' => '2.00', 'remark' => 'PASSED'],
        ['min_percentage' => 84, 'max_percentage' => 86, 'grade_point' => '2.25', 'remark' => 'PASSED'],
        ['min_percentage' => 81, 'max_percentage' => 83, 'grade_point' => '2.50', 'remark' => 'PASSED'],
        ['min_percentage' => 78, 'max_percentage' => 80, 'grade_point' => '2.75', 'remark' => 'PASSED'],
        ['min_percentage' => 75, 'max_percentage' => 77, 'grade_point' => '3.00', 'remark' => 'PASSED'],
        ['min_percentage' => 70, 'max_percentage' => 74, 'grade_point' => '4.00', 'remark' => 'FAILED'],
        ['min_percentage' => 0, 'max_percentage' => 69, 'grade_point' => '5.00', 'remark' => 'FAILED'],
    ];

    /**
     * Grade point and remark for a final grade. The grade is rounded half-up to a whole number first
     * (74.50 -> 75), so whole-number ranges such as 70-74 and 75-77 leave no gaps.
     */
    public function resolve(float $percentage): ?array
    {
        $lookup = self::lookupValue($percentage);
        $scale = GradingScale::query()
            ->where('is_active', true)
            ->where('min_percentage', '<=', $lookup)
            ->where('max_percentage', '>=', $lookup)
            ->orderByDesc('min_percentage')
            ->first();

        return $scale ? ['grade_point' => (float) $scale->grade_point, 'remarks' => $scale->remark] : null;
    }

    public static function lookupValue(float $percentage): int
    {
        return intdiv((int) round($percentage * 100) + 50, 100);
    }

    /**
     * Whole-number grades from 0 to 100 that no active range covers, as readable ranges ("71-73").
     *
     * @param  iterable<array{min_percentage: mixed, max_percentage: mixed}>|null  $rows  defaults to the active scale
     * @return list<string>
     */
    public function gaps(?iterable $rows = null): array
    {
        $rows ??= GradingScale::query()->where('is_active', true)->get(['min_percentage', 'max_percentage'])->toArray();
        $covered = array_fill(0, 101, false);
        foreach ($rows as $row) {
            for ($grade = (int) ceil((float) $row['min_percentage']); $grade <= min(100, (int) floor((float) $row['max_percentage'])); $grade++) {
                $covered[$grade] = true;
            }
        }
        $gaps = [];
        $start = null;
        foreach ($covered + [101 => true] as $grade => $isCovered) {
            if (! $isCovered && $start === null) {
                $start = $grade;
            } elseif ($isCovered && $start !== null) {
                $gaps[] = $start === $grade - 1 ? (string) $start : $start.'-'.($grade - 1);
                $start = null;
            }
        }

        return $gaps;
    }

    /**
     * Replace the whole active scale at once (standard scale, Excel or photo upload). The new rows
     * must use whole-number bounds and cover 0-100 exactly once. Previous rows are kept, inactive.
     *
     * @param  list<array{min_percentage: mixed, max_percentage: mixed, grade_point: mixed, remark: mixed}>  $rows
     * @return list<GradingScale>
     */
    public function replace(array $rows, User $actor, GradingService $grading): array
    {
        $clean = $this->validateComplete($rows);

        return DB::transaction(function () use ($clean, $actor, $grading): array {
            GradingScale::query()->lockForUpdate()->get(['id']);
            $previous = GradingScale::query()->where('is_active', true)->get(['min_percentage', 'max_percentage', 'grade_point', 'remark'])->toArray();
            GradingScale::query()->where('is_active', true)->update(['is_active' => false]);
            $created = array_map(fn (array $row): GradingScale => GradingScale::create($row + ['is_active' => true]), $clean);
            $grading->audit($actor, 'grading_scale.replaced', null, null, ['previous' => $previous, 'rows' => $clean]);

            return $created;
        });
    }

    /** @return list<array{min_percentage: int, max_percentage: int, grade_point: string, remark: string}> */
    public function validateComplete(array $rows): array
    {
        $errors = [];
        $clean = [];
        foreach (array_values($rows) as $index => $row) {
            $label = 'Row '.($index + 1);
            $min = $row['min_percentage'] ?? null;
            $max = $row['max_percentage'] ?? null;
            $point = is_numeric($row['grade_point'] ?? null) ? number_format((float) $row['grade_point'], 2, '.', '') : (string) ($row['grade_point'] ?? '');
            $remark = strtoupper(trim((string) ($row['remark'] ?? '')));
            if (! is_numeric($min) || ! is_numeric($max) || (float) $min != (int) $min || (float) $max != (int) $max) {
                $errors[] = "{$label}: minimum and maximum must be whole numbers.";

                continue;
            }
            if ((int) $min < 0 || (int) $max > 100 || (int) $min > (int) $max) {
                $errors[] = "{$label}: the range must be within 0-100 with the minimum not above the maximum.";
            }
            if (! in_array($point, self::GRADE_POINTS, true)) {
                $errors[] = "{$label}: grade point must be one of ".implode(', ', self::GRADE_POINTS).'.';
            }
            if (! in_array($remark, self::REMARKS, true)) {
                $errors[] = "{$label}: remark must be PASSED or FAILED.";
            }
            $clean[] = ['min_percentage' => (int) $min, 'max_percentage' => (int) $max, 'grade_point' => $point, 'remark' => $remark];
        }
        if ($clean === []) {
            $errors[] = 'Add at least one range.';
        }
        if ($errors === []) {
            $counts = array_fill(0, 101, 0);
            foreach ($clean as $row) {
                for ($grade = $row['min_percentage']; $grade <= $row['max_percentage']; $grade++) {
                    $counts[$grade]++;
                }
            }
            $overlaps = array_keys(array_filter($counts, fn (int $count): bool => $count > 1));
            if ($overlaps !== []) {
                $errors[] = 'Ranges overlap at '.implode(', ', array_slice($overlaps, 0, 10)).(count($overlaps) > 10 ? '...' : '').'.';
            }
            if ($gaps = $this->gaps($clean)) {
                $errors[] = 'These grades are not covered by any range: '.implode(', ', $gaps).'.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages(['rows' => $errors]);
        }
        usort($clean, fn (array $a, array $b): int => $b['min_percentage'] <=> $a['min_percentage']);

        return $clean;
    }
}
