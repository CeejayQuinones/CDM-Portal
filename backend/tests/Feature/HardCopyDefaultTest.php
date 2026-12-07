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
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** "Hard copy required from every student" on a Document Type. */
class HardCopyDefaultTest extends TestCase
{
    use RefreshDatabase;

    private DocumentType $form137;

    private User $registrar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DocumentTypesSeeder::class);
        $this->form137 = DocumentType::query()->where('document_name', 'Form 137')->firstOrFail();
        $this->registrar = $this->user(Role::REGISTRAR_STAFF);
    }

    public function test_turning_it_on_requires_the_hard_copy_from_current_students_only_and_notifies_them(): void
    {
        $fresh = $this->student('26-20001', 'regular');
        $irregular = $this->student('26-20002', 'irregular');
        $graduated = $this->student('26-20003', 'graduated');
        $received = $this->student('26-20004', 'regular');
        $staffSet = $this->student('26-20005', 'regular');
        $uploaded = $this->student('26-20006', 'regular');
        $this->document($received, ['physical_copy_status' => 'submitted', 'physical_copy_requirement_source' => 'registrar']);
        $this->document($staffSet, ['physical_copy_status' => 'required', 'physical_copy_requirement_source' => 'registrar', 'physical_copy_instruction' => 'Window 2 only.']);
        $this->document($uploaded, ['file_path' => 'student-documents/'.$uploaded->id.'/f.pdf', 'availability_status' => 'available', 'verification_status' => 'verified']);

        Sanctum::actingAs($this->registrar);
        $this->patchJson('/api/registrar/document-types/'.$this->form137->id, ['physical_copy_required' => true])->assertOk()
            ->assertJsonPath('data.physical_copy_required', true)
            ->assertJsonPath('message', 'Document type updated successfully. The hard copy is now required from 3 Students.');

        foreach ([$fresh, $irregular, $uploaded] as $student) {
            $document = $this->row($student);
            $this->assertSame('required', $document->physical_copy_status);
            $this->assertSame('document_type', $document->physical_copy_requirement_source);
            $this->assertSame($this->registrar->id, $document->physical_copy_required_by_user_id);
            $this->assertSame(1, $student->user->notifications()->where('data->event', 'hard_copy_required')->count());
            $this->assertDatabaseHas('student_record_audit_events', ['student_id' => $student->id, 'action' => 'student_document_hard_copy_required_by_type']);
        }
        // The uploaded digital copy is kept; only the hard-copy status changed.
        $this->assertSame('verified', $this->row($uploaded)->verification_status);
        $this->assertNull($this->row($graduated));
        $this->assertSame('submitted', $this->row($received)->physical_copy_status);
        $this->assertSame('Window 2 only.', $this->row($staffSet)->physical_copy_instruction);
        $this->assertSame('registrar', $this->row($staffSet)->physical_copy_requirement_source);
        foreach ([$graduated, $received, $staffSet] as $student) {
            $this->assertSame(0, $student->user->notifications()->count());
        }

        // The Student sees it in Record Requirements and the Registrar sees where it came from.
        Sanctum::actingAs($fresh->user);
        $items = collect($this->getJson('/api/student/settings')->assertOk()->json('data.record_requirements.items'))->keyBy('name');
        $this->assertSame('required', $items['Form 137']['physical_status']);
        $this->assertTrue($items['Form 137']['physical_required_for_all']);

        // Saving again without changing the setting does nothing more.
        Sanctum::actingAs($this->registrar);
        $this->patchJson('/api/registrar/document-types/'.$this->form137->id, ['physical_copy_required' => true, 'processing_days' => 2])
            ->assertOk()->assertJsonPath('message', 'Document type updated successfully.');
        $this->assertSame(1, $fresh->user->notifications()->count());

        // A Student added while the setting is on starts with it.
        $late = $this->student('26-20007', 'regular');
        $this->assertSame('required', $this->row($late)->physical_copy_status);
        $this->assertSame('document_type', $this->row($late)->physical_copy_requirement_source);
    }

    public function test_turning_it_off_clears_only_what_the_setting_created(): void
    {
        $awaiting = $this->student('26-20011', 'regular');
        $handedIn = $this->student('26-20012', 'regular');
        $staffSet = $this->student('26-20013', 'regular');
        $this->document($staffSet, ['physical_copy_status' => 'required', 'physical_copy_requirement_source' => 'registrar']);

        Sanctum::actingAs($this->registrar);
        $this->patchJson('/api/registrar/document-types/'.$this->form137->id, ['physical_copy_required' => true])->assertOk();
        $this->patchJson('/api/students/'.$handedIn->id.'/record-requirements/'.$this->form137->id.'/receive')->assertOk();

        $this->patchJson('/api/registrar/document-types/'.$this->form137->id, ['physical_copy_required' => false])->assertOk()
            ->assertJsonPath('message', 'Document type updated successfully. The hard-copy requirement was removed for 1 Student still awaiting it.');

        $this->assertSame('not_required', $this->row($awaiting)->physical_copy_status);
        $this->assertNull($this->row($awaiting)->physical_copy_requirement_source);
        $this->assertSame(1, $awaiting->user->notifications()->where('data->event', 'hard_copy_cancelled')->count());
        $this->assertSame('submitted', $this->row($handedIn)->physical_copy_status);
        $this->assertSame('required', $this->row($staffSet)->physical_copy_status);
        $this->assertSame(0, $staffSet->user->notifications()->count());
        $this->assertDatabaseHas('student_record_audit_events', ['student_id' => $awaiting->id, 'action' => 'student_document_hard_copy_released_by_type']);
    }

    public function test_only_active_student_uploaded_records_can_carry_it(): void
    {
        $student = $this->student('26-20021', 'regular');
        $official = DocumentType::query()->where('document_name', 'Transcript of Records')->firstOrFail();
        Sanctum::actingAs($this->registrar);
        $this->patchJson('/api/registrar/document-types/'.$official->id, ['physical_copy_required' => true])->assertUnprocessable();
        $this->assertFalse($official->fresh()->physical_copy_required);
        $this->assertNull($this->row($student, $official));

        // Disabling the type turns the setting off and releases what it required.
        $this->patchJson('/api/registrar/document-types/'.$this->form137->id, ['physical_copy_required' => true])->assertOk();
        $this->patchJson('/api/registrar/document-types/'.$this->form137->id, ['status' => 'inactive'])->assertOk()
            ->assertJsonPath('data.physical_copy_required', false);
        $this->assertSame('not_required', $this->row($student)->physical_copy_status);
    }

    private function row(Student $student, ?DocumentType $type = null): ?StudentDocument
    {
        return StudentDocument::query()->where('student_id', $student->id)->where('document_type_id', ($type ?? $this->form137)->id)->first();
    }

    /** @param array<string, mixed> $attributes */
    private function document(Student $student, array $attributes): StudentDocument
    {
        return StudentDocument::query()->create(['student_id' => $student->id, 'document_type_id' => $this->form137->id, ...$attributes]);
    }

    private function student(string $number, string $status): Student
    {
        $user = $this->user(Role::STUDENT);
        $profile = UserProfile::query()->create(['user_id' => $user->id, 'first_name' => 'Hard', 'last_name' => 'Copy', 'gender' => 'Prefer not to say']);
        DB::table('departments')->insertOrIgnore(['id' => 1, 'department_code' => 'IT', 'department_name' => 'IT', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $course = DB::table('courses')->insertGetId(['department_id' => 1, 'course_code' => 'BSIT-'.$number, 'course_name' => 'BSIT', 'years' => 4, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $curriculum = DB::table('curriculums')->insertGetId(['course_id' => $course, 'curriculum_code' => 'CUR-'.$number, 'curriculum_name' => 'Curriculum', 'effective_year' => 2026, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return Student::query()->create(['user_id' => $user->id, 'user_profile_id' => $profile->id, 'course_id' => $course, 'curriculum_id' => $curriculum, 'student_number' => $number, 'admission_date' => today(), 'year_level' => 1, 'student_status' => $status]);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role_id' => Role::query()->firstOrCreate(['role_name' => $role])->id, 'status' => 'active']);
    }
}
