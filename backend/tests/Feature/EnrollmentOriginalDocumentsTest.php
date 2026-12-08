<?php

namespace Tests\Feature;

use App\Models\Cabinet;
use App\Models\CabinetSlot;
use App\Models\DocumentType;
use App\Models\Enrollment\EnrollmentApplication;
use App\Models\Notification;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\StudentRecordLocation;
use App\Services\Admission\AdmissionCompletionService;
use App\Services\Enrollment\EnrollmentWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\EnrollmentAcademicFixture;
use Tests\TestCase;

/**
 * No one becomes a Student without original documents: after approval, first-time applicants hand
 * them in on a Registrar schedule; the Registrar ticks them off, files them in a cabinet slot and
 * marks the hand-in complete; only then can enrollment be finalized.
 */
class EnrollmentOriginalDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private array $f;

    private const BASE = '/api/enrollment/physical-documents';

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = EnrollmentAcademicFixture::create('orig');
        $this->asRegistrar();
    }

    private function asRegistrar(): void
    {
        Sanctum::actingAs($this->f['registrar']);
        $this->withHeader('X-CDM-Client', 'desktop');
    }

    private function approvedFirstTimeApplication(int $caseIndex = 1): array
    {
        $case = $this->f['cases'][$caseIndex];
        app(AdmissionCompletionService::class)->accept($this->f['registrar'], $case['applicant']->id, [
            'version' => $case['applicant']->version, 'result_id' => $case['result']->id,
            'result_version' => $case['result']->version, 'course_id' => $this->f['course']->id,
            'curriculum_id' => $this->f['curriculum']->id, 'confirmed' => true,
        ]);
        $workflow = app(EnrollmentWorkflowService::class);
        $application = $workflow->create($case['user']->fresh(), ['period_id' => $this->f['period']->id, 'classification' => 'regular']);
        foreach (['submit', 'review', 'approve'] as $action) {
            $application = $workflow->mutate($action === 'submit' ? $case['user']->fresh() : $this->f['registrar'], $application->id, $action,
                ['version' => $application->version, 'notes' => 'Reviewed.']);
        }

        return [$case, $application];
    }

    private function documents(): array
    {
        $make = fn (string $name) => DocumentType::create(['document_name' => $name, 'status' => 'active', 'processing_fee' => 0, 'processing_days' => 1, 'requires_appointment' => false]);

        return [$make('Original Form 138'), $make('Original PSA Birth Certificate')];
    }

    private function slot(?int $capacity = null): CabinetSlot
    {
        $cabinet = Cabinet::firstOrCreate(['cabinet_code' => 'NEW-26'], ['rows' => 1, 'columns' => 2]);

        return CabinetSlot::create(['cabinet_id' => $cabinet->id, 'slot_code' => 'S'.(CabinetSlot::count() + 1), 'capacity' => $capacity, 'status' => 'active']);
    }

    private function handInSession(array $types, array $extra = []): array
    {
        return $this->postJson(self::BASE.'/sessions', array_replace([
            'period_id' => $this->f['period']->id, 'title' => 'First-year originals', 'scheduled_date' => now('Asia/Manila')->addDay()->toDateString(),
            'starts_at' => '08:00', 'ends_at' => '12:00', 'venue' => 'Registrar Office, Window 2',
            'instructions' => 'Bring a photocopy of each.', 'document_type_ids' => array_map(fn ($t) => $t->id, $types),
        ], $extra))->assertCreated()->json('data');
    }

    private function readyToFinalize(EnrollmentApplication $application): EnrollmentApplication
    {
        $this->postJson('/api/enrollment/academic/applications/'.$application->id.'/subjects', ['version' => $application->fresh()->version, 'subject_ids' => []])->assertOk();
        $this->postJson('/api/enrollment/academic/applications/'.$application->id.'/assign', ['version' => $application->fresh()->version, 'section_id' => $this->f['section']->id])->assertOk();

        return $application->fresh();
    }

    public function test_a_first_time_applicant_becomes_a_student_only_after_the_originals_are_received_and_filed(): void
    {
        [$case, $application] = $this->approvedFirstTimeApplication();
        [$form138, $psa] = $this->documents();
        $slot = $this->slot();

        // Approved and waiting for a schedule; the Registrar sees the period's required documents as the suggestion.
        $this->getJson(self::BASE.'?period_id='.$this->f['period']->id)->assertOk()
            ->assertJsonPath('data.waiting.0.application_id', $application->id)
            ->assertJsonPath('data.waiting.0.applicant_number', $case['applicant']->applicant_number);

        // Finalize is refused before the hand-in.
        $application = $this->readyToFinalize($application);
        $this->postJson('/api/enrollment/academic/applications/'.$application->id.'/finalize', ['version' => $application->version, 'confirmed' => true])
            ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'original documents'));
        $this->assertSame(Role::GUEST, $case['user']->fresh('role')->role->role_name);

        // Schedule everyone waiting; the applicant is told when and where.
        $session = $this->handInSession([$form138, $psa]);
        $this->postJson(self::BASE.'/sessions/'.$session['id'].'/assign', ['all_waiting' => true])->assertOk()->assertJsonPath('data.assigned', 1);
        $this->assertTrue($case['user']->notifications()->where('data->event', 'physical_scheduled')->exists());
        $this->getJson(self::BASE)->assertOk()->assertJsonCount(0, 'data.waiting')->assertJsonPath('data.sessions.0.assigned_count', 1);

        // The applicant sees the schedule and checklist, never the filing location.
        Sanctum::actingAs($case['user']->fresh());
        $this->withHeader('X-CDM-Client', 'web');
        $mine = $this->getJson('/api/enrollment/applications/'.$application->id)->assertOk()
            ->assertJsonPath('data.physical_documents.status', 'scheduled')
            ->assertJsonPath('data.physical_documents.session.venue', 'Registrar Office, Window 2')
            ->assertJsonPath('data.physical_documents.session.starts_at', '08:00')
            ->assertJsonCount(2, 'data.physical_documents.documents')->json('data');
        $this->assertArrayNotHasKey('cabinet_slot', $mine['physical_documents']);
        $this->assertStringNotContainsString('NEW-26', json_encode($mine));
        $this->asRegistrar();

        // One original received: the hand-in can be saved but not completed.
        $checkin = $this->getJson(self::BASE.'/sessions/'.$session['id'])->assertOk()->json('data.applicants.0.checkin');
        $partial = $this->putJson(self::BASE.'/applications/'.$application->id, [
            'version' => $checkin['version'], 'received_document_type_ids' => [$form138->id], 'cabinet_slot_id' => $slot->id, 'complete' => false,
        ])->assertOk()->json('data');
        $this->putJson(self::BASE.'/applications/'.$application->id, [
            'version' => $partial['version'], 'received_document_type_ids' => [$form138->id], 'cabinet_slot_id' => $slot->id, 'complete' => true,
        ])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'Original PSA Birth Certificate'));
        $this->putJson(self::BASE.'/applications/'.$application->id, [
            'version' => $partial['version'], 'received_document_type_ids' => [$form138->id, $psa->id], 'cabinet_slot_id' => null, 'complete' => true,
        ])->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'cabinet slot'));
        $this->putJson(self::BASE.'/applications/'.$application->id, [
            'version' => $partial['version'], 'received_document_type_ids' => [$form138->id, $psa->id], 'cabinet_slot_id' => $slot->id, 'complete' => true,
        ])->assertOk()->assertJsonPath('data.completed_by', $this->f['registrar']->id);
        $this->assertTrue($case['user']->notifications()->where('data->event', 'physical_completed')->exists());

        // Now finalize creates the Student with the originals marked received and the filing location set.
        $enrolled = $this->postJson('/api/enrollment/academic/applications/'.$application->id.'/finalize', ['version' => $application->fresh()->version, 'confirmed' => true])
            ->assertOk()->assertJsonPath('data.status', 'enrolled')->json('data');
        $student = Student::findOrFail($enrolled['student_id']);
        $this->assertSame(Role::STUDENT, $case['user']->fresh('role')->role->role_name);
        $this->assertSame($slot->id, StudentRecordLocation::where('student_id', $student->id)->value('cabinet_slot_id'));
        foreach ([$form138, $psa] as $type) {
            $document = StudentDocument::where('student_id', $student->id)->where('document_type_id', $type->id)->firstOrFail();
            $this->assertSame('submitted', $document->physical_copy_status);
            $this->assertNotNull($document->physical_copy_received_at);
            $this->assertSame($this->f['registrar']->id, $document->physical_copy_received_by_user_id);
        }
        $this->assertDatabaseHas('student_record_audit_events', ['student_id' => $student->id, 'action' => 'physical_record_location_changed']);
        $this->assertDatabaseHas('enrollment_workflow_events', ['action' => 'enrollment.physical_completed', 'subject_id' => $application->id]);

        // An enrolled hand-in is no longer edited here; filing changes go through Student Records.
        $this->putJson(self::BASE.'/applications/'.$application->id, [
            'version' => 3, 'received_document_type_ids' => [], 'complete' => false,
        ])->assertConflict();
    }

    public function test_schedules_respect_capacity_and_cancelling_returns_applicants_to_the_waiting_list(): void
    {
        [$first, $one] = $this->approvedFirstTimeApplication(1);
        [$second, $two] = $this->approvedFirstTimeApplication(2);
        [$form138] = $this->documents();

        $small = $this->handInSession([$form138], ['capacity' => 1]);
        $this->postJson(self::BASE.'/sessions/'.$small['id'].'/assign', ['application_ids' => [$one->id, $two->id]])->assertConflict();
        $this->postJson(self::BASE.'/sessions/'.$small['id'].'/assign', ['application_ids' => [$one->id]])->assertOk();
        $this->getJson(self::BASE)->assertOk()->assertJsonCount(1, 'data.waiting')->assertJsonPath('data.waiting.0.application_id', $two->id);

        // Past dates are refused for new schedules.
        $this->postJson(self::BASE.'/sessions', [
            'period_id' => $this->f['period']->id, 'title' => 'Late', 'scheduled_date' => now('Asia/Manila')->subDay()->toDateString(),
            'starts_at' => '08:00', 'ends_at' => '09:00', 'venue' => 'Registrar', 'document_type_ids' => [$form138->id],
        ])->assertUnprocessable();

        $this->postJson(self::BASE.'/sessions/'.$small['id'].'/cancel', ['version' => $small['version']])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertTrue($first['user']->notifications()->where('data->event', 'physical_schedule_cancelled')->exists());
        $this->getJson(self::BASE)->assertOk()->assertJsonCount(2, 'data.waiting');

        Sanctum::actingAs($first['user']->fresh());
        $this->withHeader('X-CDM-Client', 'web');
        $this->getJson('/api/enrollment/applications/'.$one->id)->assertOk()->assertJsonPath('data.physical_documents.status', 'waiting')
            ->assertJsonPath('data.physical_documents.session', null);
    }

    public function test_only_registrar_staff_manage_hand_ins_and_continuing_students_are_not_held(): void
    {
        [$case, $application] = $this->approvedFirstTimeApplication();
        Sanctum::actingAs($case['user']->fresh());
        $this->withHeader('X-CDM-Client', 'web');
        $this->getJson(self::BASE)->assertForbidden();
        $this->putJson(self::BASE.'/applications/'.$application->id, ['version' => 1, 'received_document_type_ids' => [], 'complete' => true])->assertForbidden();

        // The fixture's continuing Student (an existing academic record) has no hand-in step.
        $this->asRegistrar();
        $continuing = $this->f['application']->fresh();
        $this->assertNotNull($continuing->student_id);
        $this->getJson('/api/enrollment/applications/'.$continuing->id)->assertOk()->assertJsonPath('data.physical_documents', null);
        [$form138] = $this->documents();
        $session = $this->handInSession([$form138]);
        $this->postJson(self::BASE.'/sessions/'.$session['id'].'/assign', ['application_ids' => [$continuing->id]])->assertUnprocessable();
    }
}
