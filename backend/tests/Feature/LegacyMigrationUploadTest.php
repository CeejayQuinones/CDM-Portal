<?php

namespace Tests\Feature;

use App\Jobs\CommitLegacyMigrationBatch;
use App\Models\AcademicYear;
use App\Services\StudentRecords\LegacyMigrationApprovalService;
use App\Services\StudentRecords\LegacyMigrationCommitService;
use App\Services\StudentRecords\LegacyUploadService;
use App\Models\HistoricalGradeRecord;
use App\Models\Semester;
use App\Models\LegacyMigrationBatch;
use App\Models\LegacyMigrationUpload;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentRecords\LegacyFieldRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\EnrollmentAcademicFixture;
use Tests\TestCase;

class LegacyMigrationUploadTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/registrar/legacy-migration';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_registrar_migrates_an_access_excel_export_from_upload_to_official_records(): void
    {
        $f = EnrollmentAcademicFixture::create('lmu');
        $token = $this->token($f['registrar']);
        $existing = $f['student']->student_number;
        // An Access "Students" table exported to Excel: its own column names, codes and date styles.
        $file = $this->workbook([
            ['Stud No', 'Surname', 'First Name', 'Ext', 'Sex', 'Course', 'Yr Level', 'Status', 'Date Admitted', 'Birthdate'],
            ['18-00001', 'Muñoz', 'José', 'Jr.', 'M', 'Info Tech', '4th Year', 'Graduate', Date::PHPToExcel(new \DateTime('2018-08-01')), '3/14/2000'],
            ['25-00002', 'Peña', 'Ma. Cristina', '', 'F', 'Info Tech', 'II', 'Regular', '8/1/2025 0:00:00', ''],
            [$existing, 'Already', 'There', '', 'F', 'Info Tech', '1', 'Regular', '2026-08-01', ''],
        ]);

        $upload = $this->withToken($token)->post(self::API.'/uploads', ['entity' => 'students', 'file' => $file], ['Accept' => 'application/json'])
            ->assertCreated()->json('data');
        $detail = $this->withToken($token)->getJson(self::API.'/uploads/'.$upload['id'])->assertOk()
            ->assertJsonPath('data.state', 'scanned')->assertJsonPath('data.row_count', 3)->json('data');
        $suggested = $detail['scan']['suggested_mapping'];
        $this->assertSame([0, 1, 2, 3, 4, 5, 6, 7, 8, 9], [$suggested['student_number'], $suggested['last_name'], $suggested['first_name'],
            $suggested['suffix'], $suggested['gender'], $suggested['course_code'], $suggested['year_level'], $suggested['student_status'],
            $suggested['admission_date'], $suggested['birth_date']]);
        $this->assertSame(['Info Tech' => 3], $detail['scan']['columns'][5]['distinct']);
        $this->assertStringNotContainsString('Mu', (string) DB::table('legacy_migration_uploads')->value('scan'));

        $this->withToken($token)->postJson(self::API.'/uploads/'.$upload['id'].'/settings', [
            'mapping' => $suggested,
            'defaults' => ['record_reference' => 'MS Access Students table, 2026 export'],
            'values' => ['course_code' => ['Info Tech' => $f['course']->course_code]],
            'date_order' => 'mdy', 'auto_curriculum' => true, 'skip_existing' => true,
        ])->assertOk()->assertJsonPath('data.state', 'ready')->assertJsonPath('data.skipped_count', 1)
            ->assertJsonPath('data.batch.status', 'preflighted')->assertJsonPath('data.batch.by_status.ready', 2);
        $this->assertSame(0, Student::query()->whereIn('student_number', ['18-00001', '25-00002'])->count());

        $batch = LegacyMigrationBatch::query()->firstOrFail();
        $this->withToken($token)->postJson(self::API.'/batches/'.$batch->id.'/commit', ['source_sha256' => $batch->source_sha256])->assertStatus(428);
        $this->withToken($token)->postJson('/api/step-up/verify', ['password' => 'password'])->assertOk();
        $this->withToken($token)->postJson(self::API.'/batches/'.$batch->id.'/commit', ['source_sha256' => $batch->source_sha256])
            ->assertUnprocessable()->assertJsonValidationErrors('batch');
        $this->withToken($token)->postJson(self::API.'/batches/'.$batch->id.'/approve', [
            'source_sha256' => $batch->source_sha256, 'reconciled_row_count' => 2,
            'approval_reference' => 'Reconciled with Access count 2026-12-07', 'backup_reference' => 'Backup cdm_portal 2026-12-07 0957',
        ])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->withToken($token)->postJson(self::API.'/batches/'.$batch->id.'/commit', ['source_sha256' => str_repeat('0', 64)])
            ->assertUnprocessable()->assertJsonValidationErrors('source_sha256');
        $this->withToken($token)->postJson(self::API.'/batches/'.$batch->id.'/commit', ['source_sha256' => $batch->source_sha256])
            ->assertOk();

        $alumnus = Student::query()->where('student_number', '18-00001')->firstOrFail();
        $this->assertSame('graduated', $alumnus->student_status);
        $this->assertSame(4, $alumnus->year_level);
        $this->assertSame('2018-08-01', $alumnus->admission_date->toDateString());
        $this->assertSame('inactive', $alumnus->user->status);
        $this->assertSame(['José', 'Muñoz', 'Jr.', 'Male', '2000-03-14'], [$alumnus->userProfile->first_name, $alumnus->userProfile->last_name,
            $alumnus->userProfile->suffix, $alumnus->userProfile->gender, $alumnus->userProfile->birth_date?->toDateString()]);
        $this->assertSame($f['curriculum']->id, $alumnus->curriculum_id);
        $this->assertSame(2, Student::query()->where('student_number', '25-00002')->firstOrFail()->year_level);
        $this->assertSame($f['registrar']->id, $batch->fresh()->committed_by);
        $finished = LegacyMigrationUpload::query()->firstOrFail();
        $this->assertSame('imported', $finished->state);
        $this->assertNull($finished->storage_path);
        $this->assertSame([], Storage::disk('local')->files('legacy-uploads'));
    }

    public function test_previous_grades_import_after_students_with_terms_and_results_translated(): void
    {
        $f = EnrollmentAcademicFixture::create('lmg');
        $token = $this->token($f['registrar']);
        $number = $f['student']->student_number;
        // A past term from the Access era, already set up in CDM Portal.
        $year = AcademicYear::query()->create(['school_year' => '2019-2020', 'start_date' => '2019-08-01', 'end_date' => '2020-05-31', 'status' => 'completed']);
        $semester = Semester::query()->create(['semester_name' => 'First Semester 2019', 'semester_order' => 1, 'status' => 'inactive']);
        $file = $this->csvFile([
            'Stud No,SY,Sem,Subj Code,Rating,Remarks,Units',
            "{$number},SY 2019-20,1st,{$f['subjects'][0]->subject_code},1.75,PASSED,3",
            "{$number},SY 2019-20,1st,{$f['subjects'][1]->subject_code},5.0,F,3",
        ]);
        $upload = $this->withToken($token)->post(self::API.'/uploads', ['entity' => 'grades', 'file' => $file], ['Accept' => 'application/json'])->json('data');
        $mapping = $this->withToken($token)->getJson(self::API.'/uploads/'.$upload['id'])->json('data.scan.suggested_mapping');
        $this->assertSame([0, 1, 2, 3, 4, 5, 6], [$mapping['student_number'], $mapping['academic_year'], $mapping['semester'],
            $mapping['subject_code'], $mapping['final_grade'], $mapping['remarks'], $mapping['credited_units']]);

        $settings = [
            'mapping' => $mapping,
            'defaults' => ['source_reference' => 'Access Grades table'],
            'values' => ['academic_year' => ['SY 2019-20' => $year->school_year], 'semester' => ['1st' => $semester->semester_name]],
            'date_order' => 'mdy',
        ];
        // The official result is never inferred from Remarks unless the Registrar says Remarks holds it.
        $this->withToken($token)->postJson(self::API.'/uploads/'.$upload['id'].'/settings', $settings)
            ->assertUnprocessable()->assertJsonValidationErrors('mapping.official_result');
        $this->withToken($token)->postJson(self::API.'/uploads/'.$upload['id'].'/settings', $settings + ['result_from_remarks' => true])->assertOk()->assertJsonPath('data.state', 'ready')->assertJsonPath('data.batch.by_status.ready', 2);

        $batch = LegacyMigrationBatch::query()->firstOrFail();
        $this->withToken($token)->postJson('/api/step-up/verify', ['password' => 'password'])->assertOk();
        $this->withToken($token)->postJson(self::API.'/batches/'.$batch->id.'/approve', [
            'source_sha256' => $batch->source_sha256, 'reconciled_row_count' => 2,
            'approval_reference' => 'Grades reconciled 2026-12-07', 'backup_reference' => 'Backup taken 2026-12-07 10:00',
        ])->assertOk();
        $this->withToken($token)->postJson(self::API.'/batches/'.$batch->id.'/commit', ['source_sha256' => $batch->source_sha256])->assertOk();

        $this->assertEqualsCanonicalizing(['Passed', 'Failed'], HistoricalGradeRecord::query()->where('student_id', $f['student']->id)->pluck('official_result')->all());
    }

    public function test_problem_rows_are_listed_for_fixing_and_the_file_can_be_mapped_again_or_discarded(): void
    {
        $f = EnrollmentAcademicFixture::create('lmx');
        $token = $this->token($f['registrar']);
        $file = $this->csvFile([
            'Student No,Last Name,First Name,Sex,Course,Year,Status,Date Admitted',
            "19-00001,Reyes,Ana,F,{$f['course']->course_code},4,graduated,8/1/2019",
            '19-00002,Cruz,Ben,M,Nursing,4,graduated,8/1/2019',
        ]);
        $upload = $this->withToken($token)->post(self::API.'/uploads', ['entity' => 'students', 'file' => $file], ['Accept' => 'application/json'])->json('data');
        $mapping = $this->withToken($token)->getJson(self::API.'/uploads/'.$upload['id'])->json('data.scan.suggested_mapping');
        $settings = ['mapping' => $mapping, 'defaults' => ['record_reference' => 'Access export'], 'date_order' => 'mdy', 'auto_curriculum' => true];

        $this->withToken($token)->postJson(self::API.'/uploads/'.$upload['id'].'/settings', $settings)->assertOk()
            ->assertJsonPath('data.batch.by_status.ready', 1)->assertJsonPath('data.batch.by_status.needs_review', 1);
        $batch = LegacyMigrationBatch::query()->firstOrFail();
        $this->assertSame(['unknown_course' => 1], $batch->rows()->whereNotNull('reason_code')->pluck('reason_code')->countBy()->all());
        $csv = $this->withToken($token)->get(self::API.'/batches/'.$batch->id.'/exceptions')->assertOk()->streamedContent();
        $this->assertStringContainsString('3,19-00002,"Program/course is not in CDM Portal"', $csv);
        $this->assertStringNotContainsString('19-00001', $csv);

        $reopened = $this->withToken($token)->postJson(self::API.'/uploads/'.$upload['id'].'/remap')->assertOk()->assertJsonPath('data.state', 'scanned');
        // Empty saved maps must reach the page as JSON objects: an array silently loses named translations.
        $this->assertStringContainsString('"values":{}', $reopened->getContent());
        $this->assertSame(0, LegacyMigrationBatch::query()->count());
        $this->withToken($token)->postJson(self::API.'/uploads/'.$upload['id'].'/settings', $settings)->assertOk()->assertJsonPath('data.batch.by_status.needs_review', 1);

        $this->withToken($token)->deleteJson(self::API.'/uploads/'.$upload['id'])->assertOk();
        $this->assertSame(0, LegacyMigrationBatch::query()->count());
        $this->assertSame('discarded', LegacyMigrationUpload::query()->value('state'));
        $this->assertSame([], Storage::disk('local')->files('legacy-uploads'));
        $this->assertSame(0, Student::query()->where('student_number', '19-00001')->count());
    }

    public function test_required_fields_must_be_mapped_and_only_registrars_can_migrate(): void
    {
        $f = EnrollmentAcademicFixture::create('lmr');
        $token = $this->token($f['registrar']);
        $upload = $this->withToken($token)->post(self::API.'/uploads', ['entity' => 'students', 'file' => $this->csvFile(['Name,Remarks', 'Ana,ok'])], ['Accept' => 'application/json'])->json('data');
        $this->withToken($token)->postJson(self::API.'/uploads/'.$upload['id'].'/settings', ['mapping' => ['first_name' => 0], 'date_order' => 'mdy'])
            ->assertUnprocessable();
        $this->withToken($token)->postJson(self::API.'/uploads/'.$upload['id'].'/settings', ['mapping' => ['nickname' => 0], 'date_order' => 'mdy'])
            ->assertUnprocessable()->assertJsonValidationErrors('mapping');

        $admin = User::factory()->create(['role_id' => Role::query()->firstOrCreate(['role_name' => Role::ADMIN])->id]);
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($admin))->getJson(self::API.'/uploads')->assertForbidden();
        $this->withToken($this->token($admin))->post(self::API.'/uploads', ['entity' => 'students', 'file' => $this->csvFile(['a', 'b'])], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_large_import_runs_in_slices_that_resume_where_they_stopped(): void
    {
        $f = EnrollmentAcademicFixture::create('lms');
        $lines = ['Student No,Last Name,First Name,Sex,Course,Year,Status,Date Admitted'];
        for ($i = 1; $i <= 150; $i++) {
            $lines[] = sprintf('17-%05d,Reyes,Ana,F,%s,4,graduated,8/1/2017', $i, $f['course']->course_code);
        }
        $upload = app(LegacyUploadService::class)->create($this->csvFile($lines), 'students', $f['registrar'])->fresh();
        app(LegacyUploadService::class)->configure($upload, ['mapping' => $upload->scan['suggested_mapping'],
            'defaults' => ['record_reference' => 'Access export'], 'values' => [], 'date_order' => 'mdy',
            'auto_curriculum' => true, 'skip_existing' => true, 'result_from_remarks' => false]);
        $batch = LegacyMigrationBatch::query()->firstOrFail();
        app(LegacyMigrationApprovalService::class)->approve($batch, $f['registrar'], [
            'source_sha256' => $batch->source_sha256, 'reconciled_row_count' => 150,
            'approval_reference' => 'Reconciled 150 rows', 'backup_reference' => 'Backup before slice test',
        ]);

        // A zero-second budget commits exactly one 100-row chunk and leaves the batch resumable.
        $report = app(LegacyMigrationCommitService::class)->commit($batch->fresh(), $f['registrar'], 0);
        $this->assertSame(['importing', 100, 50], [$report['status'], $report['by_status']['imported'], $report['by_status']['ready']]);
        $batch->update(['job_state' => 'commit_queued']);
        CommitLegacyMigrationBatch::dispatch($batch->id, $f['registrar']->id);

        $this->assertSame('imported', $batch->fresh()->status);
        $this->assertNull($batch->fresh()->job_state);
        $this->assertSame(150, Student::query()->where('student_number', 'like', '17-%')->count());
    }

    public function test_codes_that_differ_only_in_capitals_use_the_portal_spelling(): void
    {
        $f = EnrollmentAcademicFixture::create('lmc');
        $code = $f['course']->course_code;
        $written = mb_strtolower($code) === $code ? mb_strtoupper($code) : mb_strtolower($code); // e.g. "BSEd" for "BSED"
        $this->assertNotSame($code, $written);
        $upload = app(LegacyUploadService::class)->create($this->csvFile([
            'Student No,Last Name,First Name,Sex,Course,Year,Status,Date Admitted',
            "16-00001,Reyes,Ana,F,{$written},4,graduated,8/1/2016",
        ]), 'students', $f['registrar'])->fresh();

        app(LegacyUploadService::class)->configure($upload, ['mapping' => $upload->scan['suggested_mapping'],
            'defaults' => ['record_reference' => 'Access export'], 'values' => [], 'date_order' => 'mdy',
            'auto_curriculum' => true, 'skip_existing' => true, 'result_from_remarks' => false]);

        $batch = LegacyMigrationBatch::query()->firstOrFail();
        $this->assertSame(['ready' => 1], $batch->rows()->pluck('status')->countBy()->all());
        $this->assertSame($code, $batch->rows()->firstOrFail()->payload['course_code']);
    }

    public function test_a_file_over_the_row_limit_asks_to_be_split(): void
    {
        $f = EnrollmentAcademicFixture::create('lml');
        $lines = ['Student No,Last Name'];
        for ($i = 0; $i <= LegacyUploadService::MAX_ROWS; $i++) {
            $lines[] = "x{$i},Reyes";
        }
        $upload = app(LegacyUploadService::class)->create($this->csvFile($lines), 'students', $f['registrar'])->fresh();

        $this->assertSame('failed', $upload->state);
        $this->assertStringContainsString('Split it into smaller files', $upload->error);
    }

    public function test_access_style_values_are_cleaned_deterministically(): void
    {
        $this->assertSame('2018-08-01', LegacyFieldRules::date('8/1/2018 0:00:00'));
        $this->assertSame('2018-01-08', LegacyFieldRules::date('8/1/2018', 'dmy'));
        $this->assertSame('2018-08-01', LegacyFieldRules::date('01-Aug-2018'));
        $this->assertSame('1999-12-31', LegacyFieldRules::date('12/31/99'));
        $this->assertNull(LegacyFieldRules::date('2/30/2018'));
        $this->assertSame('2018-08-01', LegacyFieldRules::date((string) Date::PHPToExcel(new \DateTime('2018-08-01'))));
        $this->assertSame(['3', '4', '2', '1'], array_map(fn ($value) => LegacyFieldRules::clean('year_level', $value), ['3rd Year', 'IV', 'Second Year', '1']));
        $this->assertSame(['graduated', 'leave_of_absence', 'transferred'], array_map(fn ($value) => LegacyFieldRules::clean('student_status', $value), ['Alumni', 'LOA', 'Transferred Out']));
        $this->assertSame(['Male', 'Female', 'Incomplete'], [LegacyFieldRules::clean('gender', 'm'), LegacyFieldRules::clean('gender', 'F'), LegacyFieldRules::clean('official_result', 'INC.')]);
    }

    private function token(User $user): string
    {
        return $user->createToken('desktop', ['client:desktop'])->plainTextToken;
    }

    /** @param  list<list<mixed>>  $rows */
    private function workbook(array $rows): UploadedFile
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray($rows, null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'access-export-').'.xlsx';
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, 'Students.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    /** @param  list<string>  $lines */
    private function csvFile(array $lines): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('export.csv', implode("\r\n", $lines)."\r\n");
    }
}
