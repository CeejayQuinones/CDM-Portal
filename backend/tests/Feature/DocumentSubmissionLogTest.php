<?php

namespace Tests\Feature;

use App\Models\DocumentType;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\User;
use App\Models\UserProfile;
use Database\Seeders\DocumentTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\EnrollmentAcademicFixture;
use Tests\TestCase;

class DocumentSubmissionLogTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/registrar/document-submissions';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DocumentTypesSeeder::class);
    }

    public function test_registrar_sees_what_each_student_submitted_and_when_with_review_outcomes(): void
    {
        Storage::fake('local');
        $student = $this->student('26-20001', 'Lara');
        $other = $this->student('26-20002', 'Miguel');
        $registrar = $this->user(Role::REGISTRAR_STAFF);
        UserProfile::query()->create(['user_id' => $registrar->id, 'first_name' => 'Rhea', 'last_name' => 'Registrar', 'gender' => 'Prefer not to say']);
        $goodMoral = DocumentType::query()->where('document_name', 'Good Moral Certificate')->firstOrFail();
        $form137 = DocumentType::query()->where('document_name', 'Form 137')->firstOrFail();

        $this->travelTo(now()->subDays(3));
        $this->upload($student, $goodMoral, 'first.pdf');
        $document = StudentDocument::query()->where('student_id', $student->id)->firstOrFail();
        Sanctum::actingAs($registrar);
        $this->patchJson('/api/student-documents/'.$document->id.'/needs-resubmission', ['version' => 1, 'reason' => 'The scan is unreadable.'])->assertOk();
        $this->travelBack();

        $this->upload($student, $goodMoral, 'replacement.pdf');
        $this->upload($other, $form137, 'form-137.pdf');

        Sanctum::actingAs($registrar);
        $response = $this->withHeader('X-CDM-Client', 'desktop')->getJson(self::URL)->assertOk();
        $rows = collect($response->json('data.data'));
        $this->assertSame(3, $response->json('data.total'));
        // Newest first, each with who, what, which version, when, where it came from and where it stands.
        $this->assertSame(['Form 137', 'Good Moral Certificate', 'Good Moral Certificate'], $rows->pluck('document_name')->all());
        $this->assertSame([1, 2, 1], $rows->pluck('version')->all());
        $this->assertSame(['pending', 'pending', 'rejected'], $rows->pluck('state')->all());
        $this->assertSame(['student', 'student', 'student'], $rows->pluck('source')->all());
        $this->assertSame('Lara Student', $rows[1]['student_name']);
        $this->assertSame('26-20001', $rows[1]['student_number']);
        $this->assertSame($student->id, $rows[1]['student_id']);
        $this->assertSame('Rhea Registrar', $rows[2]['reviewed_by']);
        $this->assertNotNull($rows[2]['reviewed_at']);
        $this->assertSame('The scan is unreadable.', $rows[2]['review_remark']);
        $this->assertFalse($rows[2]['is_current']);
        // The log never reveals where files are kept.
        $this->assertStringNotContainsString('file_path', $response->getContent());
        $this->assertStringNotContainsString('student-documents/', $response->getContent());
        $this->assertSame(['awaiting_review' => 2, 'submitted_today' => 2, 'submitted_this_week' => 3, 'needs_resubmission' => 0], $response->json('summary'));
        $this->assertNotContains('Birth Certificate', collect($response->json('document_types'))->pluck('name')->all());

        // Filters narrow the log the way the Registrar works through it.
        $this->getJson(self::URL.'?state=pending&search=lara')->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.version', 2);
        $this->getJson(self::URL.'?document_type_id='.$form137->id)->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson(self::URL.'?search=26-20002')->assertOk()->assertJsonPath('data.data.0.student_name', 'Miguel Student');
        $this->getJson(self::URL.'?to='.now()->subDays(2)->toDateString())->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.state', 'rejected');
        $this->getJson(self::URL.'?from='.now()->toDateString().'&sort=oldest')->assertOk()
            ->assertJsonPath('data.data.0.document_name', 'Good Moral Certificate');
        $this->getJson(self::URL.'?state=archived')->assertUnprocessable();
        $this->getJson(self::URL.'?from=2026-12-06&to=2026-12-01')->assertUnprocessable();

        // A Registrar upload that replaces a waiting file is labelled as such, and the waiting one as replaced.
        $this->post('/api/registrar/student-documents/'.$document->id.'/upload', [
            'file' => UploadedFile::fake()->create('registrar-scan.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertSuccessful();
        $latest = $this->getJson(self::URL.'?search=lara')->assertOk()->json('data.data');
        $this->assertSame('registrar', $latest[0]['source']);
        $this->assertSame('replaced', collect($latest)->firstWhere('version', 2)['state']);
    }

    public function test_enrollment_uploads_appear_while_waiting_for_review_and_only_staff_can_read_the_log(): void
    {
        $f = EnrollmentAcademicFixture::create('submission-log');
        $form138 = DocumentType::query()->where('document_name', 'Form 138')->firstOrFail();
        DB::table('enrollment_documents')->insert([
            'application_id' => $f['application']->id, 'document_type_id' => $form138->id,
            'file_path' => 'enrollment/'.$f['application']->id.'/form-138.pdf', 'original_name' => 'form-138.pdf',
            'mime_type' => 'application/pdf', 'created_at' => now(), 'updated_at' => now(),
        ]);

        Sanctum::actingAs($f['registrar']);
        $row = $this->withHeader('X-CDM-Client', 'desktop')->getJson(self::URL.'?source=enrollment')->assertOk()
            ->assertJsonPath('data.total', 1)->json('data.data.0');
        $this->assertSame('enrollment', $row['kind']);
        $this->assertSame('pending', $row['state']);
        $this->assertSame($f['application']->id, $row['application_id']);
        $this->assertSame($f['student']->student_number, $row['student_number']);
        $this->assertSame('Form 138', $row['document_name']);
        $csv = $this->withHeader('X-CDM-Client', 'desktop')->get(self::URL.'/export?format=csv&source=enrollment')->assertOk()->getContent();
        $this->assertStringContainsString('Enrollment upload', $csv);
        $this->assertStringContainsString($f['student']->student_number, $csv);
        $this->assertStringStartsWith('%PDF', $this->withHeader('X-CDM-Client', 'desktop')->get(self::URL.'/export?format=pdf')->assertOk()->getContent());
        $this->assertStringStartsWith('PK', $this->withHeader('X-CDM-Client', 'desktop')->get(self::URL.'/export?format=xlsx')->assertOk()->getContent());

        Sanctum::actingAs($f['user']);
        $this->withHeader('X-CDM-Client', 'web')->getJson(self::URL)->assertForbidden();
        $this->withHeader('X-CDM-Client', 'web')->getJson(self::URL.'/export?format=csv')->assertForbidden();
        Sanctum::actingAs($f['professorUser']);
        $this->withHeader('X-CDM-Client', 'web')->getJson(self::URL)->assertForbidden();
        $this->withHeader('X-CDM-Client', 'web')->getJson(self::URL.'/export?format=csv')->assertForbidden();
    }

    public function test_every_page_matches_the_full_log_in_both_orders_when_records_and_enrollment_uploads_mix(): void
    {
        $f = EnrollmentAcademicFixture::create('submission-pages');
        $types = DocumentType::query()->whereNot('document_name', 'Birth Certificate')->orderBy('id')->get();
        // 7 Student Records versions (even days) and 5 enrollment uploads (odd days), so pages of 10 mix both sources.
        $document = DB::table('student_documents')->insertGetId(['student_id' => $f['student']->id, 'document_type_id' => $types[0]->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach (range(1, 7) as $version) {
            DB::table('student_document_submissions')->insert(['student_document_id' => $document, 'version' => $version, 'file_path' => "records/v$version.pdf",
                'submitted_at' => now()->subDays(30 - $version * 2), 'verification_status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ($types->slice(1, 5)->values() as $i => $type) {
            DB::table('enrollment_documents')->insert([
                'application_id' => $f['application']->id, 'document_type_id' => $type->id, 'file_path' => "enrollment/upload-$i.pdf",
                'original_name' => "upload-$i.pdf", 'mime_type' => 'application/pdf', 'created_at' => now(), 'updated_at' => now()->subDays(27 - $i * 2),
            ]);
        }

        Sanctum::actingAs($f['registrar']);
        foreach (['newest', 'oldest'] as $sort) {
            $all = $this->withHeader('X-CDM-Client', 'desktop')->getJson(self::URL.'?per_page=100&sort='.$sort)->assertOk()->json('data');
            $this->assertSame(12, $all['total']);
            $oldestFirst = ['record', 'enrollment', 'record', 'enrollment', 'record', 'enrollment', 'record', 'enrollment', 'record', 'enrollment', 'record', 'record'];
            $this->assertSame($oldestFirst, collect($all['data'])->pluck('kind')->when($sort === 'newest', fn ($kinds) => $kinds->reverse())->values()->all());
            $paged = collect([1, 2])->flatMap(fn (int $page) => $this->getJson(self::URL."?per_page=10&page=$page&sort=$sort")->assertOk()
                ->assertJsonPath('data.total', 12)->assertJsonPath('data.last_page', 2)->json('data.data'));
            $this->assertSame(collect($all['data'])->pluck('id')->all(), $paged->pluck('id')->all());
        }
    }

    private function upload(Student $student, DocumentType $type, string $name): void
    {
        Sanctum::actingAs($student->user);
        $this->post('/api/student/settings/record-requirements/'.$type->id.'/upload', [
            'file' => UploadedFile::fake()->create($name, 10, 'application/pdf'),
        ], ['Accept' => 'application/json', 'X-CDM-Client' => 'web'])->assertCreated();
    }

    private function student(string $number, string $first): Student
    {
        $user = $this->user(Role::STUDENT);
        $profile = UserProfile::query()->create(['user_id' => $user->id, 'first_name' => $first, 'last_name' => 'Student', 'gender' => 'Prefer not to say']);
        DB::table('departments')->insertOrIgnore(['id' => 1, 'department_code' => 'IT', 'department_name' => 'IT', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $course = DB::table('courses')->insertGetId(['department_id' => 1, 'course_code' => 'BSIT-'.$number, 'course_name' => 'BSIT', 'years' => 4, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $curriculum = DB::table('curriculums')->insertGetId(['course_id' => $course, 'curriculum_code' => 'CUR-'.$number, 'curriculum_name' => 'Curriculum', 'effective_year' => 2026, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return Student::query()->create(['user_id' => $user->id, 'user_profile_id' => $profile->id, 'course_id' => $course, 'curriculum_id' => $curriculum, 'student_number' => $number, 'admission_date' => today(), 'year_level' => 1, 'student_status' => 'regular']);
    }

    private function user(string $role): User
    {
        $roleModel = Role::query()->firstOrCreate(['role_name' => $role]);

        return User::factory()->create(['role_id' => $roleModel->id, 'status' => 'active']);
    }
}
