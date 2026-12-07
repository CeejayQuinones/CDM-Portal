<?php

namespace Tests\Feature;

use App\Models\LegacyMigrationBatch;
use App\Models\User;
use App\Services\StudentRecords\LegacyFieldRules;
use App\Services\StudentRecords\LegacyUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EnrollmentAcademicFixture;
use Tests\TestCase;

/** Regression tests for problems found while auditing the Registrar-run MS Access migration. */
class LegacyMigrationAuditTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/registrar/legacy-migration';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_translations_for_values_containing_dots_are_kept_intact(): void
    {
        $f = EnrollmentAcademicFixture::create('ad1');
        $token = $this->token($f['registrar']);
        $upload = $this->upload($token, 'students', [
            'Student No,Last Name,First Name,Sex,Course,Year,Status,Date Admitted',
            '16-00001,Reyes,Ana,F,B.S. Information Technology,4,graduated,8/1/2016',
        ]);

        $this->withToken($token)->postJson(self::API.'/uploads/'.$upload['id'].'/settings', [
            'mapping' => $upload['mapping'], 'defaults' => ['record_reference' => 'Access export'],
            'values' => ['course_code' => ['B.S. Information Technology' => $f['course']->course_code]],
            'date_order' => 'mdy',
        ])->assertOk()->assertJsonPath('data.batch.by_status.ready', 1);
    }

    public function test_rows_to_fix_report_the_row_number_in_the_uploaded_file(): void
    {
        $f = EnrollmentAcademicFixture::create('ad2');
        $token = $this->token($f['registrar']);
        $existing = $f['student']->student_number;
        $upload = $this->upload($token, 'students', [
            'Student No,Last Name,First Name,Sex,Course,Year,Status,Date Admitted',
            "{$existing},Already,There,F,{$f['course']->course_code},1,regular,8/1/2026",   // row 2: skipped
            ',,,,,,,',                                                                   // row 3: blank
            "16-00002,Cruz,Ben,M,Nursing,4,graduated,8/1/2016",                          // row 4: problem
        ]);
        $this->withToken($token)->postJson(self::API.'/uploads/'.$upload['id'].'/settings', [
            'mapping' => $upload['mapping'], 'defaults' => ['record_reference' => 'Access export'], 'date_order' => 'mdy',
        ])->assertOk();

        $batch = LegacyMigrationBatch::query()->firstOrFail();
        $csv = $this->withToken($token)->get(self::API.'/batches/'.$batch->id.'/exceptions')->assertOk()->streamedContent();
        $this->assertStringContainsString("\n4,16-00002,", $csv);
    }

    public function test_access_values_that_excel_turns_into_numbers_are_restored(): void
    {
        // A bare year is not an Excel day number; it must not become 1905-07-07.
        $this->assertNull(LegacyFieldRules::date('2015'));
        $this->assertSame('2015-08-03', LegacyFieldRules::date('42219'));
        // A mobile number stored as a number loses its leading zero.
        $this->assertSame('09171234567', LegacyFieldRules::clean('contact_number', '9171234567'));
        $this->assertSame('09171234567', LegacyFieldRules::clean('contact_number', '09171234567'));
        $this->assertSame('(02) 8123-4567', LegacyFieldRules::clean('contact_number', '(02) 8123-4567'));
    }

    public function test_a_file_whose_students_are_all_imported_already_says_so(): void
    {
        $f = EnrollmentAcademicFixture::create('ad4');
        $token = $this->token($f['registrar']);
        $upload = $this->upload($token, 'students', [
            'Student No,Last Name,First Name,Sex,Course,Year,Status,Date Admitted',
            "{$f['student']->student_number},Already,There,F,{$f['course']->course_code},1,regular,8/1/2026",
        ]);
        $this->withToken($token)->postJson(self::API.'/uploads/'.$upload['id'].'/settings', [
            'mapping' => $upload['mapping'], 'defaults' => ['record_reference' => 'Access export'], 'date_order' => 'mdy',
        ])->assertOk()->assertJsonPath('data.state', 'failed')
            ->assertJsonPath('data.error', 'All 1 students in this file are already in CDM Portal, so there is nothing new to import.');
    }

    public function test_an_excel_file_reported_as_zip_is_accepted(): void
    {
        $f = EnrollmentAcademicFixture::create('ad5');
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet;
        $book->getActiveSheet()->fromArray([['Student No', 'Last Name'], ['16-00001', 'Reyes']]);
        $path = tempnam(sys_get_temp_dir(), 'zipxlsx').'.xlsx';
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
        // Some servers identify .xlsx files only as ZIP archives.
        $file = new UploadedFile($path, 'Students.xlsx', 'application/zip', null, true);

        $this->withToken($this->token($f['registrar']))
            ->post(self::API.'/uploads', ['entity' => 'students', 'file' => $file], ['Accept' => 'application/json'])
            ->assertCreated();
    }

    public function test_an_approved_batch_that_cannot_import_can_be_withdrawn_and_checked_again(): void
    {
        $f = EnrollmentAcademicFixture::create('ad6');
        $token = $this->token($f['registrar']);
        $upload = $this->upload($token, 'students', [
            'Student No,Last Name,First Name,Sex,Course,Year,Status,Date Admitted',
            "16-00001,Reyes,Ana,F,{$f['course']->course_code},4,graduated,8/1/2016",
        ]);
        $this->withToken($token)->postJson(self::API.'/uploads/'.$upload['id'].'/settings', [
            'mapping' => $upload['mapping'], 'defaults' => ['record_reference' => 'Access export'], 'date_order' => 'mdy',
        ])->assertOk();
        $batch = LegacyMigrationBatch::query()->firstOrFail();
        $this->withToken($token)->postJson('/api/step-up/verify', ['password' => 'password'])->assertOk();
        $this->withToken($token)->postJson(self::API.'/batches/'.$batch->id.'/approve', [
            'source_sha256' => $batch->source_sha256, 'reconciled_row_count' => 1,
            'approval_reference' => 'Reconciled one row', 'backup_reference' => 'Backup before import',
        ])->assertOk();

        // After approval someone adds the same student by hand, so the import can never pass.
        $f['student']->update(['student_number' => '16-00001']);
        $this->withToken($token)->postJson(self::API.'/batches/'.$batch->id.'/commit', ['source_sha256' => $batch->source_sha256])->assertOk();
        $this->assertSame(['approved', 'failed'], [$batch->fresh()->status, $batch->fresh()->job_state]);
        $this->withToken($token)->postJson(self::API.'/batches/'.$batch->id.'/recheck')->assertUnprocessable();

        $this->withToken($token)->postJson(self::API.'/batches/'.$batch->id.'/withdraw')->assertOk()
            ->assertJsonPath('data.status', 'preflighted')->assertJsonPath('data.approved_by', null);
        $this->withToken($token)->postJson(self::API.'/batches/'.$batch->id.'/recheck')->assertOk();
        $this->assertSame(['student_already_exists' => 1], $batch->rows()->pluck('reason_code')->countBy()->all());
        // A batch that is no longer approved has nothing to withdraw.
        $this->withToken($token)->postJson(self::API.'/batches/'.$batch->id.'/withdraw')->assertUnprocessable();
    }

    private function token(User $user): string
    {
        return $user->createToken('desktop', ['client:desktop'])->plainTextToken;
    }

    /** @param  list<string>  $lines */
    private function upload(string $token, string $entity, array $lines): array
    {
        $file = UploadedFile::fake()->createWithContent('export.csv', implode("\r\n", $lines)."\r\n");
        $upload = $this->withToken($token)->post(self::API.'/uploads', ['entity' => $entity, 'file' => $file], ['Accept' => 'application/json'])->json('data');
        $upload['mapping'] = $this->withToken($token)->getJson(self::API.'/uploads/'.$upload['id'])->json('data.scan.suggested_mapping');

        return $upload;
    }
}
