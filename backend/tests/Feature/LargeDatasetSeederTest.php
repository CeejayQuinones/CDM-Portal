<?php

namespace Tests\Feature;

use App\Models\Enrollment\EnrollmentPeriod;
use App\Models\Student;
use App\Models\User;
use App\Services\Enrollment\RetakePetitionEligibility;
use App\Services\StudentRecords\DocumentSubmissionLog;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\LargeDatasetCleanupSeeder;
use Database\Seeders\LargeDatasetSeeder;
use Database\Seeders\ValidationProgramCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class LargeDatasetSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_generated_accounts_use_pass1234_unless_a_validation_password_is_set(): void
    {
        $previous = getenv('VALIDATION_DATA_PASSWORD');
        try {
            putenv('VALIDATION_DATA_PASSWORD');
            $this->assertTrue(Hash::check('pass1234', LargeDatasetSeeder::validationPassword()));

            putenv('VALIDATION_DATA_PASSWORD=short');
            try {
                LargeDatasetSeeder::validationPassword();
                $this->fail('A short validation password should be rejected.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('at least 8 characters', $exception->getMessage());
            }

            putenv('VALIDATION_DATA_PASSWORD=validation-only-123');
            $this->assertTrue(Hash::check('validation-only-123', LargeDatasetSeeder::validationPassword()));
        } finally {
            $previous === false ? putenv('VALIDATION_DATA_PASSWORD') : putenv('VALIDATION_DATA_PASSWORD='.$previous);
        }
    }

    public function test_development_account_emails_come_from_the_environment(): void
    {
        $this->assertSame('registrar1@example.test', \Database\Seeders\UserProfilesSeeder::accountEmail('registrar1'));
        $this->assertSame('student1@example.test', \Database\Seeders\UserProfilesSeeder::accountEmail('student1'));
        $previous = [$_ENV['VALIDATION_DATA_EMAIL'] ?? null, $_SERVER['VALIDATION_DATA_EMAIL'] ?? null, getenv('VALIDATION_DATA_EMAIL')];
        try {
            $_ENV['VALIDATION_DATA_EMAIL'] = $_SERVER['VALIDATION_DATA_EMAIL'] = 'Inbox.Owner@Example.org';
            putenv('VALIDATION_DATA_EMAIL=Inbox.Owner@Example.org');
            $this->assertSame('inbox.owner+registrar1@example.org', \Database\Seeders\UserProfilesSeeder::accountEmail('registrar1'));
            $this->assertSame('inbox.owner@example.org', \Database\Seeders\UserProfilesSeeder::accountEmail('student1'));
        } finally {
            $_ENV['VALIDATION_DATA_EMAIL'] = $previous[0];
            $_SERVER['VALIDATION_DATA_EMAIL'] = $previous[1];
            putenv('VALIDATION_DATA_EMAIL='.($previous[2] === false ? '' : $previous[2]));
        }
        $this->assertStringNotContainsString('@gmail.com', file_get_contents(base_path('database/seeders/UserProfilesSeeder.php')));
    }

    public function test_generated_accounts_get_unique_plus_addresses_of_one_validation_inbox(): void
    {
        $set = function (?string $value): void {
            foreach ([&$_ENV, &$_SERVER] as &$bag) {
                if ($value === null) {
                    unset($bag['VALIDATION_DATA_EMAIL']);
                } else {
                    $bag['VALIDATION_DATA_EMAIL'] = $value;
                }
            }
            $value === null ? putenv('VALIDATION_DATA_EMAIL') : putenv('VALIDATION_DATA_EMAIL='.$value);
        };
        $previous = $_ENV['VALIDATION_DATA_EMAIL'] ?? null;
        try {
            $set(null);
            $this->assertNull(LargeDatasetSeeder::validationEmail('s26-00001'));

            $set(' Tester@Example.org ');
            $this->assertSame('tester+s26-00001@example.org', LargeDatasetSeeder::validationEmail('s26-00001'));
            $this->assertSame('tester+fac007@example.org', LargeDatasetSeeder::validationEmail('fac007'));

            $set('tester+tag@example.org');
            try {
                LargeDatasetSeeder::validationEmail('s26-00001');
                $this->fail('A tagged validation inbox should be rejected.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('without a "+" tag', $exception->getMessage());
            }
        } finally {
            $set($previous);
        }
    }

    public function test_existing_portal_database_name_requires_an_explicit_local_host_opt_in(): void
    {
        LargeDatasetSeeder::assertSafeSeedTarget('cdm_portal_validation', null, false, null);
        LargeDatasetSeeder::assertSafeSeedTarget(':memory:', null, false, null);
        try {
            LargeDatasetSeeder::assertSafeSeedTarget(null, null, true, null);
            $this->fail('An unnamed database must be refused.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('named database', $exception->getMessage());
        }

        foreach ([
            ['172.25.48.1', true, null],
            ['172.25.48.1', true, '127.0.0.1'],
            ['172.25.48.1', false, '172.25.48.1'],
            [null, true, null],
        ] as [$host, $isLocal, $confirmedHost]) {
            try {
                LargeDatasetSeeder::assertSafeSeedTarget('cdm_portal', $host, $isLocal, $confirmedHost);
                $this->fail('The portal database must require a local environment and matching host confirmation.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('VALIDATION_ALLOW_LOCAL_CDM_PORTAL_HOST', $exception->getMessage());
            }
        }

        $connection = DB::connection();
        $previousName = $connection->getDatabaseName();
        $connection->setDatabaseName('cdm_portal');
        try {
            $this->seed(LargeDatasetSeeder::class);
            $this->fail('The existing portal database must be refused without a local host opt-in.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('VALIDATION_ALLOW_LOCAL_CDM_PORTAL_HOST', $exception->getMessage());
        } finally {
            $connection->setDatabaseName($previousName);
        }

        $this->assertDatabaseCount('generated_data_records', 0);
    }

    public function test_disposable_local_portal_database_name_allows_an_exact_host_opt_in(): void
    {
        $this->expectNotToPerformAssertions();
        LargeDatasetSeeder::assertSafeSeedTarget('cdm_portal', '172.25.48.1', true, '172.25.48.1');
    }

    public function test_untracked_cabinet_conflict_is_rejected_before_cleanup(): void
    {
        $this->seed(DatabaseSeeder::class);
        $cabinetId = DB::table('cabinets')->insertGetId([
            'cabinet_code' => 'B', 'rows' => 1, 'columns' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            $this->seed(LargeDatasetSeeder::class);
            $this->fail('An untracked cabinet must not be overwritten.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('untracked cabinet codes', $exception->getMessage());
        }

        $this->assertDatabaseHas('cabinets', ['id' => $cabinetId, 'cabinet_code' => 'B']);
        $this->assertDatabaseCount('generated_data_records', 0);
    }

    public function test_protected_fixture_cabinet_rolls_back_the_entire_rebuild(): void
    {
        $this->seed(DatabaseSeeder::class);
        $now = now()->startOfSecond();
        $cabinets = [];
        foreach (['B', 'G'] as $code) {
            $id = DB::table('cabinets')->insertGetId([
                'cabinet_code' => $code, 'rows' => 1, 'columns' => 1,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('generated_data_records')->insert([
                'dataset_key' => LargeDatasetSeeder::DATASET_KEY,
                'record_type' => LargeDatasetSeeder::GENERATED_CABINET_RECORD_TYPE,
                'record_id' => $id, 'record_created_at' => $now,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $cabinets[$code] = $id;
        }
        // An untracked slot represents later activity that protects cabinet G.
        $slotId = DB::table('cabinet_slots')->insertGetId([
            'cabinet_id' => $cabinets['G'], 'slot_code' => 'G1', 'capacity' => 20,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        try {
            $this->seed(LargeDatasetSeeder::class);
            $this->fail('Protected fixture rows must block a rebuild.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('protected or stale fixture records remain', $exception->getMessage());
        }

        $this->assertDatabaseHas('cabinets', ['id' => $cabinets['B'], 'cabinet_code' => 'B']);
        $this->assertDatabaseHas('cabinets', ['id' => $cabinets['G'], 'cabinet_code' => 'G']);
        $this->assertDatabaseHas('cabinet_slots', ['id' => $slotId, 'cabinet_id' => $cabinets['G']]);
        $this->assertSame(2, DB::table('generated_data_records')->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)->count());
    }

    public function test_catalog_failure_restores_older_fixture_rows(): void
    {
        $this->seed(DatabaseSeeder::class);
        $now = now()->startOfSecond();
        $cabinetId = DB::table('cabinets')->insertGetId([
            'cabinet_code' => 'B', 'rows' => 1, 'columns' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('generated_data_records')->insert([
            'dataset_key' => LargeDatasetSeeder::DATASET_KEY,
            'record_type' => LargeDatasetSeeder::GENERATED_CABINET_RECORD_TYPE,
            'record_id' => $cabinetId, 'record_created_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $effectiveYear = substr((string) DB::table('academic_years')->where('status', 'active')->value('start_date'), 0, 4);
        DB::table('curriculums')->insert([
            'course_id' => DB::table('courses')->where('course_code', 'BSIT')->value('id'),
            'curriculum_code' => 'VAL-BSCPE-'.$effectiveYear,
            'curriculum_name' => 'Existing local curriculum',
            'effective_year' => (int) $effectiveYear, 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        try {
            $this->seed(LargeDatasetSeeder::class);
            $this->fail('A conflicting existing curriculum must prevent a rebuild.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('already exists', $exception->getMessage());
        }

        $this->assertDatabaseHas('cabinets', ['id' => $cabinetId, 'cabinet_code' => 'B']);
        $this->assertDatabaseHas('generated_data_records', [
            'dataset_key' => LargeDatasetSeeder::DATASET_KEY,
            'record_type' => LargeDatasetSeeder::GENERATED_CABINET_RECORD_TYPE,
            'record_id' => $cabinetId,
        ]);
        $this->assertDatabaseMissing('courses', ['course_code' => 'BSCPE']);
    }

    public function test_existing_untracked_prototype_course_is_not_overwritten(): void
    {
        $this->seed(DatabaseSeeder::class);
        $courseId = DB::table('courses')->insertGetId([
            'department_id' => DB::table('departments')->where('department_code', 'ICS')->value('id'),
            'course_code' => 'BSCPE',
            'course_name' => 'Existing local engineering program',
            'years' => 4,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $this->seed(LargeDatasetSeeder::class);
            $this->fail('An existing untracked program must not be replaced by the prototype fixture.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('BSCPE', $exception->getMessage());
        }

        $this->assertDatabaseHas('courses', ['id' => $courseId, 'course_name' => 'Existing local engineering program']);
        $this->assertSame(0, DB::table('generated_data_records')->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)->count());
    }

    public function test_generated_records_are_realistic_hidden_from_cleanup_markers_and_safely_removable(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(LargeDatasetSeeder::class);

        foreach (['students', 'user_profiles', 'student_documents', 'document_requests', 'appointments', 'document_request_status_changes', 'cabinet_slots', 'student_record_locations'] as $table) {
            $this->assertSame(DB::table($table)->whereIn('id', DB::table('generated_data_records')->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)->where('record_type', $table)->select('record_id'))->count(), DB::table('generated_data_records')->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)->where('record_type', $table)->count());
            $this->assertGreaterThan(0, DB::table('generated_data_records')->where('record_type', $table)->count());
        }
        $this->assertSame(5_000, DB::table('generated_data_records')
            ->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)
            ->where('record_type', LargeDatasetSeeder::GENERATED_USER_RECORD_TYPE)
            ->count());
        $this->assertSame(8, DB::table('generated_data_records')
            ->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)
            ->where('record_type', LargeDatasetSeeder::GENERATED_CABINET_RECORD_TYPE)
            ->count());

        $generatedUsers = DB::table('users')
            ->join('generated_data_records', function ($join): void {
                $join
                    ->on('users.id', '=', 'generated_data_records.record_id')
                    ->on('users.created_at', '=', 'generated_data_records.record_created_at');
            })
            ->join('user_profiles', 'user_profiles.user_id', '=', 'users.id')
            ->join('students', 'students.user_id', '=', 'users.id')
            ->where('generated_data_records.dataset_key', LargeDatasetSeeder::DATASET_KEY)
            ->where('generated_data_records.record_type', LargeDatasetSeeder::GENERATED_USER_RECORD_TYPE)
            ->get([
                'users.username',
                'user_profiles.first_name',
                'user_profiles.last_name',
                'user_profiles.email',
                'students.student_number',
                'students.year_level',
            ]);

        $this->assertCount(5_000, $generatedUsers);
        $this->assertCount(5_000, $generatedUsers->pluck('username')->unique());
        $this->assertCount(5_000, $generatedUsers->pluck('email')->unique());

        $allStudentNumbersAreRealistic = true;
        $allUsernamesMatchNames = true;
        $allEmailsAreSchoolAddresses = true;

        foreach ($generatedUsers as $generatedUser) {
            $nameBase = Str::of($generatedUser->first_name.'.'.$generatedUser->last_name)
                ->ascii()
                ->lower()
                ->replaceMatches('/[^a-z0-9]+/', '.')
                ->trim('.')
                ->value();

            $allStudentNumbersAreRealistic = $allStudentNumbersAreRealistic
                && preg_match('/^(22|23|24|25|26)-\d{5}$/', $generatedUser->student_number) === 1;
            $allUsernamesMatchNames = $allUsernamesMatchNames
                && str_starts_with($generatedUser->username, substr($nameBase, 0, 20));
            $allEmailsAreSchoolAddresses = $allEmailsAreSchoolAddresses
                && preg_match('/^[a-z0-9.]+@example\.test$/', $generatedUser->email) === 1;
        }

        $this->assertTrue($allStudentNumbersAreRealistic);
        $this->assertTrue($allUsernamesMatchNames);
        $this->assertTrue($allEmailsAreSchoolAddresses);
        $programYears = DB::table('students')->join('courses', 'courses.id', '=', 'students.course_id')
            ->whereIn('students.id', DB::table('generated_data_records')
                ->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)
                ->where('record_type', 'students')->select('record_id'))
            ->selectRaw('courses.course_code, students.year_level')->distinct()->get();
        $this->assertCount(33, $programYears);
        $this->assertEqualsCanonicalizing(ValidationProgramCatalog::codes(), $programYears->pluck('course_code')->unique()->values()->all());
        $this->assertSame([1], $programYears->where('course_code', 'TCP')->pluck('year_level')->all());
        $this->assertSame(8, DB::table('generated_data_records')->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)
            ->where('record_type', 'courses')->count());
        $this->assertSame(8, DB::table('generated_data_records')->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)
            ->where('record_type', 'curriculums')->count());
        $this->assertSame(8, DB::table('courses')->where('course_name', 'like', '[TEST] %')->count());
        $this->assertSame(3, DB::table('sections')->join('courses', 'courses.id', '=', 'sections.course_id')
            ->join('departments', 'departments.id', '=', 'courses.department_id')
            ->whereIn('sections.id', DB::table('generated_data_records')
                ->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)
                ->where('record_type', 'sections')->select('record_id'))
            ->distinct()->count('departments.id'));
        $this->assertSame(135, DB::table('generated_data_records')->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)
            ->where('record_type', 'subjects')->count());
        $this->assertSame(132, DB::table('generated_data_records')->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)
            ->where('record_type', 'professors')->count());
        $enrolledCount = DB::table('generated_data_records')->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)
            ->where('record_type', 'enrollments')->count();
        $this->assertGreaterThan(3_500, $enrolledCount);
        $generatedStudents = DB::table('students')->join('users', 'users.id', '=', 'students.user_id')
            ->join('courses', 'courses.id', '=', 'students.course_id')
            ->whereIn('students.id', DB::table('generated_data_records')
                ->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)
                ->where('record_type', 'students')->select('record_id'))
            ->get(['students.id', 'students.student_number', 'students.year_level', 'students.student_status', 'users.status as account_status', 'courses.years']);
        $delayedBatch = $generatedStudents->filter(fn ($student) => str_starts_with($student->student_number, '22-'));
        $this->assertCount(250, $delayedBatch);
        $this->assertTrue($delayedBatch->every(fn ($student) => $student->student_status === 'irregular'
            && $student->account_status === 'active' && (int) $student->year_level === (int) $student->years));
        $this->assertSame(0, $delayedBatch->pluck('id')->diff(DB::table('enrollment_applications')->pluck('student_id'))->count(),
            'Every delayed 2022 student applied for this term.');
        $this->assertGreaterThan(225, $delayedBatch->pluck('id')->intersect(DB::table('enrollments')->pluck('student_id'))->count());
        $this->assertTrue($generatedStudents->where('account_status', 'inactive')
            ->every(fn ($student) => in_array($student->student_status, ['transferred', 'dropped'], true)));
        $this->assertGreaterThan(0, $generatedStudents->where('account_status', 'inactive')->count());
        $this->assertSame($enrolledCount * 4, DB::table('generated_data_records')
            ->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)
            ->where('record_type', 'enrollment_subjects')->count());
        $this->assertSame(33, DB::table('sections')->join('courses', 'courses.id', '=', 'sections.course_id')
            ->whereIn('sections.id', DB::table('generated_data_records')
                ->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)
                ->where('record_type', 'sections')->select('record_id'))
            ->selectRaw('courses.course_code, sections.year_level')->distinct()->get()->count());
        $this->assertGreaterThan(0, DB::table('section_subjects')->whereNotNull('published_at')->count());
        $this->assertGreaterThan(0, DB::table('section_subjects')->whereNull('published_at')->count());
        $this->assertSame(DB::table('generated_data_records')->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)
            ->where('record_type', 'enrollment_subjects')->count(),
            DB::table('enrollment_application_subjects')->whereIn('id', DB::table('generated_data_records')
                ->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)
                ->where('record_type', 'enrollment_application_subjects')->select('record_id'))
                ->whereNotNull('section_subject_id')->count());
        $this->assertSame(0, DB::table('enrollments')->join('sections', 'sections.id', '=', 'enrollments.section_id')
            ->selectRaw('sections.id')->groupBy('sections.id', 'sections.capacity')
            ->havingRaw('COUNT(enrollments.id) > sections.capacity')->get()->count());
        $this->assertSame(15, DB::table('enrollment_subject_petitions')->count());
        $this->assertSame(9, DB::table('enrollment_subject_petitions')->where('petition_type', 'opening')->count());
        $this->assertSame(6, DB::table('enrollment_subject_petitions')->where('petition_type', 'retake')->count());
        foreach (['pending', 'endorsed', 'declined'] as $status) {
            $this->assertSame(5, DB::table('enrollment_subject_petitions')->where('status', $status)->count());
        }
        $this->assertSame(9, DB::table('historical_grade_records')->count());
        $this->assertSame(6, DB::table('enrollment_subject_petitions as petition')
            ->join('historical_grade_records as grade', 'grade.id', '=', 'petition.failure_source_id')
            ->where('petition.petition_type', 'retake')
            ->where('petition.failure_source_type', 'verified_historical')
            ->where('grade.official_result', 'Failed')
            ->where('grade.verification_status', 'verified')->count());
        $this->assertSame(0, DB::table('section_subjects')
            ->whereIn('subject_id', DB::table('enrollment_subject_petitions')
                ->where('petition_type', 'opening')->select('subject_id'))->count());
        $this->assertSame(3, DB::table('enrollment_subject_petitions as petition')
            ->join('students as student', 'student.id', '=', 'petition.student_id')
            ->join('courses as course', 'course.id', '=', 'student.course_id')
            ->distinct()->count('course.department_id'));
        $sample = DB::table('enrollment_subject_petitions')->where('petition_type', 'retake')
            ->where('status', 'pending')->first();
        $eligible = app(RetakePetitionEligibility::class)->options(
            Student::findOrFail($sample->student_id), EnrollmentPeriod::findOrFail($sample->enrollment_period_id),
        );
        $this->assertContains((int) $sample->subject_id, $eligible->pluck('id')->all());
        $submissionGrade = DB::table('historical_grade_records')->where('subject_code', 'VALIT102')
            ->where('verification_status', 'verified')->where('official_result', 'Failed')->first();
        $this->assertNotNull($submissionGrade);
        $this->assertSame(0, DB::table('enrollment_subject_petitions')
            ->where('student_id', $submissionGrade->student_id)->where('subject_id', $submissionGrade->subject_id)->count());
        $submissionOptions = app(RetakePetitionEligibility::class)->options(
            Student::findOrFail($submissionGrade->student_id), EnrollmentPeriod::findOrFail($sample->enrollment_period_id),
        );
        $this->assertContains((int) $submissionGrade->subject_id, $submissionOptions->pluck('id')->all());
        foreach (DB::table('historical_grade_records')->where('subject_code', 'like', 'VALCP%')
            ->whereIn('verification_status', ['pending', 'verified'])->whereIn('official_result', ['Passed', 'Failed'])
            ->whereNotIn('id', DB::table('enrollment_subject_petitions')->where('petition_type', 'retake')
                ->select('failure_source_id'))->get() as $control) {
            $options = app(RetakePetitionEligibility::class)->options(
                Student::findOrFail($control->student_id), EnrollmentPeriod::findOrFail($sample->enrollment_period_id),
            );
            $this->assertNotContains((int) $control->subject_id, $options->pluck('id')->all());
        }
        $log = app(DocumentSubmissionLog::class);
        $submissions = DB::table('student_document_submissions')->count();
        $this->assertGreaterThan(5_000, $submissions);
        $this->assertSame($submissions, $log->paginate([], 10)->total());
        foreach (['pending', 'verified', 'rejected'] as $state) {
            $this->assertGreaterThan(0, $log->paginate(['state' => $state], 10)->total(), "No {$state} submissions.");
        }
        foreach (['student', 'registrar', 'imported'] as $source) {
            $this->assertGreaterThan(0, $log->paginate(['source' => $source], 10)->total(), "No {$source} submissions.");
        }
        $this->assertGreaterThan(0, DB::table('student_document_submissions')->where('version', 2)->count());
        $this->assertSame(0, DB::table('student_document_submissions')->where('submitted_at', '>', now())->count());
        $this->assertSame(0, DB::table('student_document_submissions')->whereColumn('reviewed_at', '<', 'submitted_at')->count());
        // The document points at its newest version, so that version is the current copy.
        $this->assertSame(0, DB::table('student_documents as d')->join('student_document_submissions as s', 's.student_document_id', '=', 'd.id')
            ->whereRaw('s.version = (SELECT MAX(version) FROM student_document_submissions x WHERE x.student_document_id = d.id)')
            ->where(fn ($q) => $q->whereColumn('d.file_path', '<>', 's.file_path')->orWhereColumn('d.verification_version', '<>', 's.version'))->count());
        $this->assertSame(25_000, DB::table('document_requests')->count());
        $this->assertSame(10_000, DB::table('appointments')->count());
        $this->assertSame(0, DB::table('document_requests')->whereIn('status', ['processing', 'ready_for_release', 'released'])->count());
        $this->assertSame(LargeDatasetSeeder::PENDING_REQUEST_COUNT, DB::table('document_requests')->where('status', 'pending')->count());
        $this->assertSame(LargeDatasetSeeder::APPROVED_REQUEST_COUNT, DB::table('document_requests')->where('status', 'approved')->count());
        $this->assertSame(LargeDatasetSeeder::COMPLETED_REQUEST_COUNT, DB::table('document_requests')->where('status', 'completed')->count());

        foreach ($this->visibleTextColumns() as $table => $columns) {
            foreach ($columns as $column) {
                foreach (['stress', 'faker', 'dummy', 'test', 'largedatasetseeder'] as $forbiddenTerm) {
                    if ($column === 'email' && $forbiddenTerm === 'test') {
                        // Reserved example.test addresses must never deliver to real students.
                        continue;
                    }
                    $this->assertSame(
                        0,
                        DB::table($table)->whereRaw('LOWER('.$column.') LIKE ?', ['%'.$forbiddenTerm.'%'])->count(),
                        "Unexpected visible generated marker in {$table}.{$column}.",
                    );
                }
            }
        }

        // Someone signs in to try a generated student: the leftover sign-in code and token must not
        // stop that account from being cleaned up (they go with it).
        $tried = User::query()->where('username', '<>', 'student1')
            ->whereHas('role', fn ($query) => $query->where('role_name', 'Student'))->latest('id')->firstOrFail();
        DB::table('login_otp_challenges')->insert(['public_id' => (string) Str::uuid(), 'user_id' => $tried->id, 'client' => 'web',
            'code_hash' => Hash::make('123456'), 'expires_at' => now()->addMinutes(10), 'resend_available_at' => now(),
            'created_at' => now(), 'updated_at' => now()]);
        $tried->createToken('CDM Portal API Token (web)');

        $this->seed(LargeDatasetCleanupSeeder::class);
        $this->assertDatabaseMissing('users', ['id' => $tried->id]);
        $this->assertSame(0, DB::table('login_otp_challenges')->where('user_id', $tried->id)->count());
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $tried->id)->count());

        $this->assertDatabaseCount('generated_data_records', 0);
        $this->assertDatabaseHas('users', ['username' => 'student1']);
        $this->assertDatabaseHas('students', ['student_number' => '26-00001']);
        $this->assertDatabaseHas('cabinets', ['cabinet_code' => 'A']);
        $this->assertDatabaseHas('courses', ['course_code' => 'BSCS', 'status' => 'active']);
        $this->assertDatabaseMissing('courses', ['course_code' => 'BEEd Gen']);
        $this->assertDatabaseCount('enrollment_subject_petitions', 0);
        $this->assertDatabaseCount('historical_grade_records', 0);
    }

    /** @return array<string, array<int, string>> */
    private function visibleTextColumns(): array
    {
        return [
            'users' => ['username'],
            'user_profiles' => ['first_name', 'middle_name', 'last_name', 'email', 'address'],
            'students' => ['student_number'],
            'cabinets' => ['description'],
            'student_record_locations' => ['remarks'],
            'student_documents' => ['remarks'],
            'document_requests' => ['purpose', 'remarks'],
            'appointments' => ['purpose', 'remarks'],
        ];
    }
}
