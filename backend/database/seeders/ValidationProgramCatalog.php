<?php

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Prototype programs for the opt-in validation fixture only; not an approved academic catalog. */
class ValidationProgramCatalog
{
    // Exact prototype codes from ENROLLMENT/src/constants.ts. Names are deliberately
    // marked [TEST] when created so they cannot be mistaken for approved offerings.
    public const PROGRAMS = [
        ['code' => 'BSIT', 'name' => 'BS in Information Technology', 'institute' => 'ICS', 'years' => 4],
        ['code' => 'BSCPE', 'name' => 'BS in Computer Engineering', 'institute' => 'ICS', 'years' => 4],
        ['code' => 'BEEd Gen', 'name' => 'BE in Elementary Education (General)', 'institute' => 'ITE', 'years' => 4],
        ['code' => 'BSBA HRM', 'name' => 'BSBA in Human Resource Management', 'institute' => 'IBE', 'years' => 4],
        ['code' => 'BS ENTREP', 'name' => 'BS in Entrepreneurship', 'institute' => 'IBE', 'years' => 4],
        ['code' => 'BECEd', 'name' => 'BE in Early Childhood Education', 'institute' => 'ITE', 'years' => 4],
        ['code' => 'BECEd SCI', 'name' => 'BECEd - Specialization in Science', 'institute' => 'ITE', 'years' => 4],
        ['code' => 'BTLED-ICT', 'name' => 'BT in Livelihood Education (ICT)', 'institute' => 'ITE', 'years' => 4],
        ['code' => 'TCP', 'name' => 'Teacher Certificate Program', 'institute' => 'ITE', 'years' => 1],
    ];

    public static function codes(): array
    {
        return array_column(self::PROGRAMS, 'code');
    }

    /** @return Collection<int, object{course_id: int, course_code: string, curriculum_id: int, years: int}> */
    public function seed(CarbonImmutable $now): Collection
    {
        if (app()->environment('production')) {
            throw new LogicException('Prototype validation programs cannot be seeded in production.');
        }

        $departments = DB::table('departments')->whereIn('department_code', ['ICS', 'ITE', 'IBE'])
            ->where('status', 'active')->pluck('id', 'department_code');
        if ($departments->count() !== 3) {
            throw new LogicException('Active ICS, ITE, and IBE departments are required for validation programs.');
        }
        $academicYear = DB::table('academic_years')->where('status', 'active')->orderByDesc('id')->first();
        if (! $academicYear) {
            throw new LogicException('An active academic year is required for validation programs.');
        }
        $effectiveYear = (int) substr((string) $academicYear->start_date, 0, 4);
        $rows = collect();

        foreach (self::PROGRAMS as $program) {
            if ($program['code'] === 'BSIT') {
                $course = DB::table('courses')->where('course_code', 'BSIT')->where('status', 'active')->first();
                if (! $course || (int) $course->department_id !== (int) $departments['ICS']) {
                    throw new LogicException('The existing active BSIT course must belong to ICS.');
                }
                $curriculumId = DB::table('curriculums')->where('course_id', $course->id)
                    ->where('status', 'active')->orderByDesc('effective_year')->value('id');
                if (! $curriculumId) {
                    throw new LogicException('The existing BSIT course needs an active curriculum.');
                }
                $courseId = (int) $course->id;
            } else {
                if (DB::table('courses')->where('course_code', $program['code'])->exists()) {
                    throw new LogicException('Prototype code '.$program['code'].' already exists; no existing course will be overwritten.');
                }
                $courseId = DB::table('courses')->insertGetId([
                    'department_id' => $departments[$program['institute']],
                    'course_code' => $program['code'],
                    'course_name' => '[TEST] '.$program['name'],
                    'years' => $program['years'], 'status' => 'active',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->track('courses', $courseId, $now);
                $curriculumCode = 'VAL-'.strtoupper(str_replace(' ', '-', $program['code'])).'-'.$effectiveYear;
                if (DB::table('curriculums')->where('curriculum_code', $curriculumCode)->exists()) {
                    throw new LogicException('Validation curriculum '.$curriculumCode.' already exists; no record will be overwritten.');
                }
                $curriculumId = DB::table('curriculums')->insertGetId([
                    'course_id' => $courseId, 'curriculum_code' => $curriculumCode,
                    'curriculum_name' => '[TEST] '.$program['name'].' sample curriculum',
                    'effective_year' => $effectiveYear, 'status' => 'active',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->track('curriculums', $curriculumId, $now);
            }
            $rows->push((object) [
                'course_id' => $courseId, 'course_code' => $program['code'],
                'curriculum_id' => (int) $curriculumId, 'years' => $program['years'],
            ]);
        }

        return $rows;
    }

    private function track(string $type, int $id, CarbonImmutable $now): void
    {
        DB::table('generated_data_records')->insert([
            'dataset_key' => LargeDatasetSeeder::DATASET_KEY,
            'record_type' => $type, 'record_id' => $id,
            'record_created_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}
