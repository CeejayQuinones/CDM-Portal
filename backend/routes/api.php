<?php

use App\Http\Controllers\Api\AccountProvisioningController;
use App\Http\Controllers\Api\AdminDashboardController;
use App\Http\Controllers\Api\Admission\AdmissionApplicationController;
use App\Http\Controllers\Api\Admission\AdmissionIdentityController;
use App\Http\Controllers\Api\AppointmentAvailabilityController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CampusNoticeController;
use App\Http\Controllers\Api\DashboardSummaryController;
use App\Http\Controllers\Api\Enrollment\EnrollmentAcademicController;
use App\Http\Controllers\Api\Enrollment\EnrollmentStatusController;
use App\Http\Controllers\Api\Enrollment\EnrollmentWorkflowController;
use App\Http\Controllers\Api\Enrollment\OvrfTemplateDraftController;
use App\Http\Controllers\Api\GradingController;
use App\Http\Controllers\Api\GradingExperienceController;
use App\Http\Controllers\Api\GradingMidtermController;
use App\Http\Controllers\Api\GradingScaleController;
use App\Http\Controllers\Api\HistoricalGradeController;
use App\Http\Controllers\Api\HolidayController;
use App\Http\Controllers\Api\LegacyMigrationReviewController;
use App\Http\Controllers\Api\PortalNoticeController;
use App\Http\Controllers\Api\RegistrarAppointmentBlockedDateController;
use App\Http\Controllers\Api\RegistrarCabinetController;
use App\Http\Controllers\Api\RegistrarDashboardController;
use App\Http\Controllers\Api\RegistrarDocumentRequestBatchController;
use App\Http\Controllers\Api\RegistrarDocumentRequestController;
use App\Http\Controllers\Api\RegistrarDocumentRequestWorkspaceController;
use App\Http\Controllers\Api\RegistrarDocumentTypeController;
use App\Http\Controllers\Api\RegistrarPhysicalRetrievalController;
use App\Http\Controllers\Api\RegistrarSettingsController;
use App\Http\Controllers\Api\RegistrarStudentDocumentController;
use App\Http\Controllers\Api\StepUpAuthenticationController;
use App\Http\Controllers\Api\StudentAccountActivationController;
use App\Http\Controllers\Api\StudentAccountVisitController;
use App\Http\Controllers\Api\StudentController;
use App\Http\Controllers\Api\StudentDocumentRequestController;
use App\Http\Controllers\Api\StudentRecordProductivityController;
use App\Http\Controllers\Api\StudentRecordReportController;
use App\Http\Controllers\Api\StudentRecordRequirementController;
use App\Http\Controllers\Api\LegacyMigrationUploadController;
use App\Http\Controllers\Api\StudentRosterImportController;
use App\Http\Controllers\Api\StudentSettingsController;
use App\Http\Controllers\GoogleAuthController;
use App\Http\Middleware\EnrollmentBoundary;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/auth/login/otp/verify', [AuthController::class, 'verifyLoginOtp'])->middleware('throttle:login-otp-verify');
Route::post('/auth/login/otp/resend', [AuthController::class, 'resendLoginOtp'])->middleware('throttle:login-otp-resend');
Route::post('/auth/google/exchange', [GoogleAuthController::class, 'exchange'])->middleware('throttle:google-exchange');
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('/registration/email-verification/send', [AuthController::class, 'sendEmailVerification'])
    ->middleware('throttle:email-verification-send');
Route::post('/registration/email-verification/verify', [AuthController::class, 'verifyEmail'])
    ->middleware('throttle:email-verification-verify');
Route::post('/student-account/send-code', [StudentAccountActivationController::class, 'sendCode'])->middleware('throttle:student-account-send-code');
Route::post('/student-account/verify-code', [StudentAccountActivationController::class, 'verifyCode'])->middleware('throttle:student-account-verify');
Route::post('/student-account/activate', [StudentAccountActivationController::class, 'activate'])->middleware('throttle:student-account-activate');
Route::post('/student-account/visit-requests', [StudentAccountVisitController::class, 'store'])->middleware('throttle:visit-request');
Route::get('/student-account/visit-requests/{reference}', [StudentAccountVisitController::class, 'show'])->whereUuid('reference')->middleware('throttle:visit-status');
Route::middleware(['auth:sanctum', 'client.platform'])->group(function (): void {
    Route::prefix('admin')->middleware('role.admin')->group(function (): void {
        Route::get('/dashboard', AdminDashboardController::class);
        Route::get('/registrars', [AccountProvisioningController::class, 'registrars']);
        Route::post('/registrars', [AccountProvisioningController::class, 'storeRegistrar']);
        Route::put('/registrars/{registrarStaff}', [AccountProvisioningController::class, 'updateRegistrar']);
        Route::patch('/registrars/{registrarStaff}/status', [AccountProvisioningController::class, 'registrarStatus']);
    });
    Route::prefix('registrar')->middleware('role.registrar-staff')->group(function (): void {
        Route::get('/legacy-migration/batches', [LegacyMigrationReviewController::class, 'index']);
        Route::get('/legacy-migration/batches/{batch}', [LegacyMigrationReviewController::class, 'show']);
        Route::post('/legacy-migration/batches/{batch}/approve', [LegacyMigrationReviewController::class, 'approve'])->middleware(['step-up', 'throttle:5,1,legacy-approve']);
        Route::post('/legacy-migration/batches/{batch}/recheck', [LegacyMigrationUploadController::class, 'recheck'])->middleware('throttle:10,1,legacy-recheck');
        Route::post('/legacy-migration/batches/{batch}/commit', [LegacyMigrationUploadController::class, 'commit'])->middleware(['step-up', 'throttle:5,1,legacy-commit']);
        Route::post('/legacy-migration/batches/{batch}/withdraw', [LegacyMigrationUploadController::class, 'withdraw'])->middleware(['step-up', 'throttle:5,1,legacy-withdraw']);
        Route::get('/legacy-migration/batches/{batch}/exceptions', [LegacyMigrationUploadController::class, 'exceptions'])->middleware('throttle:20,1,legacy-exceptions');
        Route::get('/legacy-migration/options', [LegacyMigrationUploadController::class, 'options']);
        Route::get('/legacy-migration/uploads', [LegacyMigrationUploadController::class, 'index']);
        Route::post('/legacy-migration/uploads', [LegacyMigrationUploadController::class, 'store'])->middleware('throttle:10,1,legacy-upload');
        Route::get('/legacy-migration/uploads/{upload}', [LegacyMigrationUploadController::class, 'show'])->whereUuid('upload');
        Route::post('/legacy-migration/uploads/{upload}/settings', [LegacyMigrationUploadController::class, 'configure'])->whereUuid('upload')->middleware('throttle:20,1,legacy-settings');
        Route::post('/legacy-migration/uploads/{upload}/remap', [LegacyMigrationUploadController::class, 'remap'])->whereUuid('upload')->middleware('throttle:20,1,legacy-remap');
        Route::delete('/legacy-migration/uploads/{upload}', [LegacyMigrationUploadController::class, 'destroy'])->whereUuid('upload')->middleware('throttle:20,1,legacy-discard');
        Route::get('/student-account/visit-requests', [StudentAccountVisitController::class, 'index']);
        Route::patch('/student-account/visit-requests/{visit}', [StudentAccountVisitController::class, 'update'])->middleware(['step-up', 'throttle:20,1']);
        Route::get('/historical-grades/options', [HistoricalGradeController::class, 'options']);
        Route::get('/historical-grades/template', [HistoricalGradeController::class, 'template'])->middleware('throttle:20,1');
        Route::post('/historical-grades/preview', [HistoricalGradeController::class, 'preview'])->middleware('throttle:10,1');
        Route::post('/historical-grades/confirm', [HistoricalGradeController::class, 'confirm'])->middleware('throttle:10,1');
        Route::get('/students/{student}/historical-grades', [HistoricalGradeController::class, 'index']);
        Route::post('/students/{student}/historical-grades', [HistoricalGradeController::class, 'store'])->middleware('throttle:20,1');
        Route::patch('/students/{student}/historical-grades/{record}', [HistoricalGradeController::class, 'correct'])->middleware('throttle:20,1');
        Route::get('/ovrf-template-drafts', [OvrfTemplateDraftController::class, 'index']);
        Route::post('/ovrf-template-drafts', [OvrfTemplateDraftController::class, 'store'])->middleware('throttle:10,1');
        Route::get('/ovrf-template-drafts/{draft}/preview', [OvrfTemplateDraftController::class, 'preview'])->whereNumber('draft')->middleware('throttle:30,1');
        Route::post('/ovrf-template-drafts/{draft}/archive', [OvrfTemplateDraftController::class, 'archive'])->whereNumber('draft')->middleware('throttle:20,1');
        Route::get('/professors', [AccountProvisioningController::class, 'professors']);
        Route::post('/professors', [AccountProvisioningController::class, 'storeProfessor']);
        Route::put('/professors/{professor}', [AccountProvisioningController::class, 'updateProfessor']);
        Route::patch('/professors/{professor}/status', [AccountProvisioningController::class, 'professorStatus']);
        Route::get('/professors/{professor}/subjects', [AccountProvisioningController::class, 'professorSubjects']);
        Route::put('/professors/{professor}/subjects', [AccountProvisioningController::class, 'syncProfessorSubjects']);
        Route::get('/professors/{professor}/teaching-assignments', [AccountProvisioningController::class, 'professorTeachingAssignments']);
        Route::put('/professors/{professor}/teaching-assignments', [AccountProvisioningController::class, 'syncProfessorTeachingAssignments'])->middleware('throttle:30,1');
    });
    Route::get('/student/dashboard', [DashboardSummaryController::class, 'student'])->middleware('role.student');
    Route::get('/professor/dashboard', [DashboardSummaryController::class, 'professor'])->middleware(['role.professor', 'professor.web']);
    Route::get('/portal-notices', PortalNoticeController::class)->middleware('throttle:60,1');
    Route::post('/portal-notices/{campusNotice}/acknowledge', [PortalNoticeController::class, 'acknowledge'])->middleware('throttle:30,1');
    Route::prefix('campus-notices')->middleware('role.registrar-or-admin')->group(function (): void {
        Route::get('/', [CampusNoticeController::class, 'index']);
        Route::post('/', [CampusNoticeController::class, 'store'])->middleware('throttle:30,1');
        Route::put('/{campusNotice}', [CampusNoticeController::class, 'update'])->middleware('throttle:30,1');
        Route::post('/{campusNotice}/publish', [CampusNoticeController::class, 'publish'])->middleware('throttle:30,1');
        Route::post('/{campusNotice}/archive', [CampusNoticeController::class, 'archive'])->middleware('throttle:30,1');
    });
    Route::prefix('grading')->middleware('professor.web')->group(function (): void {
        Route::middleware('role.registrar-or-admin')->group(function (): void {
            Route::get('/scales', [GradingScaleController::class, 'index']);
            Route::get('/scales/options', [GradingScaleController::class, 'options']);
            Route::put('/scales', [GradingScaleController::class, 'replace'])->middleware('throttle:20,1,grading-scale-replace');
            Route::post('/scales', [GradingScaleController::class, 'store']);
            Route::put('/scales/{gradingScale}', [GradingScaleController::class, 'update']);
            Route::patch('/scales/{gradingScale}/status', [GradingScaleController::class, 'status']);
            Route::get('/periods', [GradingController::class, 'periods']);
            Route::post('/periods', [GradingController::class, 'storePeriod']);
            Route::put('/periods/{gradePeriodSchedule}', [GradingController::class, 'updatePeriod']);
            Route::delete('/periods/{gradePeriodSchedule}', [GradingController::class, 'destroyPeriod']);
            Route::patch('/periods/{gradePeriodSchedule}/archive', [GradingController::class, 'archivePeriod']);
            Route::get('/periods/{gradePeriodSchedule}/late-extensions', [GradingController::class, 'lateExtensions']);
            Route::post('/periods/{gradePeriodSchedule}/late-extensions/{gradeSheet}', [GradingController::class, 'storeLateExtension'])->middleware(['throttle:20,1', 'step-up:staff']);
            Route::patch('/late-extensions/{gradeLateSubmissionExtension}/revoke', [GradingController::class, 'revokeLateExtension'])->middleware('step-up:staff');
            Route::get('/reviews', [GradingController::class, 'reviews']);
            Route::get('/reviews/{gradeSheet}', [GradingController::class, 'reviewDetail']);
            Route::post('/reviews/{gradeSheet}/{action}', [GradingController::class, 'review'])->whereIn('action', ['approve', 'return'])->middleware('step-up:staff');
            Route::get('/midterms', [GradingMidtermController::class, 'index']);
            Route::post('/midterms/{gradeSheet}/publish', [GradingMidtermController::class, 'publish'])->middleware('step-up:staff');
            Route::post('/midterms/{gradeSheet}/{action}', [GradingMidtermController::class, 'review'])->whereIn('action', ['approve', 'return'])->middleware('step-up:staff');
            Route::get('/releases', [GradingController::class, 'releases']);
            Route::post('/releases', [GradingController::class, 'storeRelease']);
            Route::put('/releases/{gradeReleaseSchedule}', [GradingController::class, 'updateRelease']);
            Route::post('/releases/{gradeReleaseSchedule}/execute', [GradingController::class, 'executeRelease'])->middleware('step-up:staff');
            Route::get('/staff/grades', [GradingExperienceController::class, 'allGrades']);
            Route::get('/staff/grades/export', [GradingExperienceController::class, 'allGradesExport'])->middleware('throttle:10,1,all-grades-export');
            Route::get('/staff/students/{student}', [GradingExperienceController::class, 'staffStudentGrades']);
            Route::get('/staff/students/{student}/export', [GradingExperienceController::class, 'staffStudentExport'])->middleware('throttle:20,1');
            Route::get('/staff/sheets/{gradeSheet}/export', [GradingExperienceController::class, 'classExport'])->middleware('throttle:20,1');
        });
        Route::middleware('role.professor')->group(function (): void {
            Route::get('/classes', [GradingController::class, 'classes']);
            Route::post('/classes/{sectionSubject}/workspace', [GradingController::class, 'workspace']);
            Route::post('/sheets/{gradeSheet}/assessments', [GradingController::class, 'storeAssessment']);
            Route::post('/sheets/{gradeSheet}/assessments/bulk', [GradingController::class, 'storeAssessmentsBulk']);
            Route::put('/sheets/{gradeSheet}/assessments/{gradeAssessment}', [GradingController::class, 'updateAssessment']);
            Route::patch('/sheets/{gradeSheet}/assessments/{gradeAssessment}/status', [GradingController::class, 'assessmentStatus']);
            Route::put('/sheets/{gradeSheet}/scores', [GradingController::class, 'scores']);
            Route::get('/sheets/{gradeSheet}/score-history', [GradingController::class, 'scoreHistory']);
            Route::post('/sheets/{gradeSheet}/score-history/{save}/restore', [GradingController::class, 'restoreScores'])->middleware('throttle:10,1');
            Route::get('/sheets/{gradeSheet}/workbook', [GradingController::class, 'exportWorkbook'])->middleware('throttle:20,1');
            Route::post('/sheets/{gradeSheet}/workbook/preview', [GradingController::class, 'previewWorkbook'])->middleware('throttle:20,1');
            Route::post('/sheets/{gradeSheet}/workbook/apply', [GradingController::class, 'applyWorkbook'])->middleware('throttle:10,1');
            Route::put('/sheets/{gradeSheet}/weights/{period}', [GradingController::class, 'weights']);
            Route::put('/sheets/{gradeSheet}/final-weights', [GradingController::class, 'finalWeights']);
            Route::put('/sheets/{gradeSheet}/zero-policy', [GradingController::class, 'zeroPolicy']);
            Route::get('/sheets/{gradeSheet}/readiness', [GradingController::class, 'readiness']);
            Route::post('/sheets/{gradeSheet}/midterm/submit', [GradingMidtermController::class, 'submit']);
            Route::post('/sheets/{gradeSheet}/submit', [GradingController::class, 'submit']);
        });
        Route::middleware('role.student')->group(function (): void {
            Route::get('/student/grades', [GradingExperienceController::class, 'studentGrades']);
            Route::get('/student/grades/export', [GradingExperienceController::class, 'studentExport'])->middleware('throttle:20,1');
        });
    });
    Route::get('/enrollment/status', EnrollmentStatusController::class)->middleware('professor.web');
    Route::get('/enrollment/eligibility', EnrollmentStatusController::class)->middleware('professor.web');
    Route::prefix('enrollment')->middleware([EnrollmentBoundary::class, 'professor.web'])->controller(EnrollmentWorkflowController::class)->group(function (): void {
        Route::get('/periods', 'periods');
        Route::post('/academic-years', 'saveAcademicYear')->middleware('throttle:30,1');
        Route::put('/academic-years/{id}', 'saveAcademicYear')->whereNumber('id')->middleware('throttle:30,1');
        Route::post('/periods', 'savePeriod')->middleware('throttle:30,1');
        Route::put('/periods/{id}', 'savePeriod')->whereNumber('id')->middleware('throttle:30,1');
        Route::get('/applications/mine', 'mine');
        Route::get('/applications', 'index');
        Route::post('/applications', 'create')->middleware('throttle:20,1');
        Route::get('/applications/{id}', 'show')->whereNumber('id');
        Route::post('/applications/{id}/{action}', 'action')->whereNumber('id')->whereIn('action', ['save', 'submit', 'cancel', 'review', 'approve', 'reject'])->middleware('throttle:30,1');
        Route::post('/applications/{id}/documents', 'upload')->whereNumber('id')->middleware('throttle:10,1');
        Route::get('/applications/{id}/documents/{document}', 'download')->whereNumber(['id', 'document']);
    });
    Route::prefix('enrollment/academic')->middleware([EnrollmentBoundary::class, 'professor.web'])->controller(EnrollmentAcademicController::class)->group(function (): void {
        Route::get('/catalog', 'catalog')->middleware('role.student');
        Route::get('/options', 'options');
        Route::get('/sections', 'sections');
        Route::post('/sections', 'saveSection')->middleware('throttle:30,1');
        Route::put('/sections/{id}', 'saveSection')->whereNumber('id')->middleware('throttle:30,1');
        Route::get('/subjects', 'subjects');
        Route::post('/subjects', 'saveSubject')->middleware('throttle:30,1');
        Route::put('/subjects/{id}', 'saveSubject')->whereNumber('id')->middleware('throttle:30,1');
        Route::get('/subjects/{subject}/professors', 'subjectProfessors')->middleware('throttle:60,1');
        Route::put('/subjects/{subject}/professors', 'syncSubjectProfessors')->middleware('throttle:30,1');
        Route::post('/subjects/{id}/{action}', 'subjectStatus')->whereNumber('id')->whereIn('action', ['archive', 'reactivate'])->middleware('throttle:30,1');
        Route::get('/schedules', 'schedules');
        Route::get('/schedules/overview', 'scheduleOverview');
        Route::post('/schedules/availability', 'scheduleAvailability')->middleware('throttle:120,1');
        Route::post('/schedules', 'saveSchedule')->middleware('throttle:30,1');
        Route::put('/schedules/{id}', 'saveSchedule')->whereNumber('id')->middleware('throttle:30,1');
        Route::post('/schedules/{id}/publish', 'publishSchedule')->whereNumber('id')->middleware('throttle:20,1');
        Route::delete('/schedules/{id}', 'deleteSchedule')->whereNumber('id')->middleware('throttle:30,1');
        Route::get('/applications/{id}', 'application')->whereNumber('id');
        Route::post('/applications/{id}/{action}', 'change')->whereNumber('id')->whereIn('action', ['subjects', 'assign', 'finalize'])->middleware('throttle:30,1');
        Route::get('/records', 'records');
        Route::get('/records/{id}/ovrf', 'ovrf')->whereNumber('id')->middleware('throttle:20,1');
        Route::get('/records/{id}', 'record')->whereNumber('id');
        Route::get('/professor', 'professor');
        Route::get('/professor/timetable', 'professorTimetable');
        Route::get('/professor/sections/{section}', 'professor')->whereNumber('section');
        Route::get('/notifications', 'notices');
        Route::patch('/notifications/read-all', 'readAllNotices')->middleware('throttle:30,1');
        Route::patch('/notifications/{id}/read', 'readNotice');
    });
    Route::prefix('enrollment/academic/petitions')->middleware([EnrollmentBoundary::class, 'professor.web'])->controller(\App\Http\Controllers\Api\Enrollment\EnrollmentSubjectPetitionController::class)->group(function (): void {
        Route::get('/mine', 'studentIndex')->middleware('role.student');
        Route::post('/mine', 'store')->middleware(['role.student', 'throttle:10,1']);
        Route::patch('/mine/{petition}/withdraw', 'withdraw')->whereNumber('petition')->middleware(['role.student', 'throttle:10,1']);
        Route::get('/', 'staffIndex')->middleware('role.registrar-or-admin');
        Route::get('/summary', 'summary')->middleware('role.registrar-or-admin');
        Route::get('/export', 'export')->middleware(['role.registrar-or-admin', 'throttle:10,1']);
        Route::patch('/{petition}/review', 'review')->whereNumber('petition')->middleware(['role.registrar-or-admin', 'throttle:20,1']);
        Route::patch('/{petition}/reopen', 'reopen')->whereNumber('petition')->middleware(['role.registrar-or-admin', 'throttle:20,1']);
    });
    // First-time applicants hand in their original documents on a Registrar schedule before finalization.
    Route::prefix('enrollment/physical-documents')->middleware([EnrollmentBoundary::class, 'professor.web', 'role.registrar-or-admin'])->controller(\App\Http\Controllers\Api\Enrollment\EnrollmentPhysicalDocumentController::class)->group(function (): void {
        Route::get('/', 'index');
        Route::post('/sessions', 'store')->middleware('throttle:30,1');
        Route::put('/sessions/{id}', 'update')->whereNumber('id')->middleware('throttle:30,1');
        Route::post('/sessions/{id}/cancel', 'cancel')->whereNumber('id')->middleware('throttle:20,1');
        Route::get('/sessions/{id}', 'roster')->whereNumber('id');
        Route::post('/sessions/{id}/assign', 'assign')->whereNumber('id')->middleware('throttle:30,1');
        Route::delete('/applications/{application}', 'unassign')->whereNumber('application')->middleware('throttle:60,1');
        Route::put('/applications/{application}', 'receive')->whereNumber('application')->middleware('throttle:120,1');
    });
    Route::prefix('enrollment/academic/back-subjects')->middleware([EnrollmentBoundary::class, 'professor.web', 'role.registrar-or-admin'])->controller(\App\Http\Controllers\Api\Enrollment\EnrollmentBackSubjectController::class)->group(function (): void {
        Route::get('/', 'index');
        Route::get('/group', 'show');
        Route::post('/petitions/{petition}/amend', 'amend')->whereNumber('petition')->middleware('throttle:20,1');
    });
    Route::get('/admission/me', AdmissionIdentityController::class);
    Route::get('/admission/applications/availability', [AdmissionApplicationController::class, 'availability']);
    Route::post('/admission/applications', [AdmissionApplicationController::class, 'store'])->middleware('throttle:5,1');
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/change-password', [AuthController::class, 'changePassword']);
    Route::post('/step-up/verify', [StepUpAuthenticationController::class, 'verify'])
        ->middleware('throttle:5,1');

    Route::middleware('role.registrar-or-admin')->group(function (): void {
        Route::get('/registrar/settings', [RegistrarSettingsController::class, 'show']);
        Route::patch('/registrar/settings/profile', [RegistrarSettingsController::class, 'updateProfile']);
        Route::patch('/registrar/settings/contact', [RegistrarSettingsController::class, 'updateContact']);
        Route::post('/registrar/settings/avatar', [RegistrarSettingsController::class, 'updateAvatar']);
        Route::delete('/registrar/settings/avatar', [RegistrarSettingsController::class, 'removeAvatar']);
        Route::get('/students', [StudentController::class, 'index']);
        Route::get('/students/roster-import/template', [StudentRosterImportController::class, 'template']);
        Route::post('/students/roster-import/preview', [StudentRosterImportController::class, 'preview'])->middleware('throttle:10,1');
        Route::post('/students/roster-import/confirm', [StudentRosterImportController::class, 'confirm'])->middleware(['step-up', 'throttle:10,1']);
        Route::get('/students/quick-search', [StudentController::class, 'quickSearch'])->middleware('throttle:60,1');
        Route::get('/student-records/productivity', [StudentRecordProductivityController::class, 'show']);
        Route::post('/student-records/saved-filters', [StudentRecordProductivityController::class, 'storeFilter']);
        Route::put('/student-records/saved-filters/{savedFilter}', [StudentRecordProductivityController::class, 'updateFilter']);
        Route::delete('/student-records/saved-filters/{savedFilter}', [StudentRecordProductivityController::class, 'destroyFilter']);
        Route::put('/student-records/preferences', [StudentRecordProductivityController::class, 'preferences']);
        Route::get('/student-record-reports/options', [StudentRecordReportController::class, 'options']);
        Route::get('/student-record-reports/{reportType}', [StudentRecordReportController::class, 'index']);
        Route::get('/student-record-reports/{reportType}/export', [StudentRecordReportController::class, 'export'])
            ->middleware('throttle:20,1');
        Route::get('/student-record-reports/{reportType}/export/excel', [StudentRecordReportController::class, 'excel'])
            ->middleware('throttle:10,1');
        Route::get('/student-record-reports/{reportType}/export/pdf', [StudentRecordReportController::class, 'pdf'])
            ->middleware('throttle:10,1');
        Route::get('/students/bulk-options', [StudentController::class, 'bulkOptions']);
        Route::patch('/students/bulk', [StudentController::class, 'bulkUpdate'])->middleware('step-up');
        Route::get('/students/{student}', [StudentController::class, 'show']);
        Route::get('/students/{student}/history', [StudentController::class, 'history']);
        Route::get('/students/{student}/history/export', [StudentController::class, 'historyExport'])->middleware('throttle:20,1');
        Route::get('/students/{student}/documents', [StudentController::class, 'documents']);
        Route::get('/registrar/document-submissions', [\App\Http\Controllers\Api\DocumentSubmissionLogController::class, 'index']);
        Route::get('/registrar/document-submissions/export', [\App\Http\Controllers\Api\DocumentSubmissionLogController::class, 'export'])->middleware('throttle:10,1');
        Route::get('/registrar/student-documents/{studentDocument}/view', [RegistrarStudentDocumentController::class, 'view']);
        Route::get('/registrar/student-documents/{studentDocument}/download', [RegistrarStudentDocumentController::class, 'download']);
        Route::patch('/student-documents/{studentDocument}/{action}', [StudentRecordRequirementController::class, 'review'])
            ->whereIn('action', ['verify', 'needs-resubmission']);
        Route::patch('/students/{student}/record-requirements/{documentType}/{action}', [StudentRecordRequirementController::class, 'physical'])
            ->whereIn('action', ['require', 'receive', 'reopen']);
        Route::patch('/students/{student}', [StudentController::class, 'update'])->middleware('step-up');
        Route::get('/students/{student}/academic-options', [StudentController::class, 'academicOptions']);
        Route::patch('/students/{student}/academic', [StudentController::class, 'updateAcademic'])->middleware('step-up');
        Route::get('/students/{student}/account-activation', [StudentAccountActivationController::class, 'show']);
        Route::post('/students/{student}/account-activation', [StudentAccountActivationController::class, 'prepare'])->middleware(['step-up', 'throttle:10,1']);
        Route::patch('/students/{student}/activation-email', [StudentAccountActivationController::class, 'correctEmail'])->middleware(['step-up', 'throttle:10,1']);
    });

    Route::middleware('role.student')->group(function (): void {
        Route::get('/student/settings', [StudentSettingsController::class, 'show']);
        Route::patch('/student/settings/profile', [StudentSettingsController::class, 'updateProfile']);
        Route::patch('/student/settings/contact', [StudentSettingsController::class, 'updateContact']);
        Route::patch('/student/settings/preferences', [StudentSettingsController::class, 'updatePreferences']);
        Route::post('/student/settings/avatar', [StudentSettingsController::class, 'updateAvatar']);
        Route::delete('/student/settings/avatar', [StudentSettingsController::class, 'removeAvatar']);
        Route::post('/student/settings/record-requirements/{documentType}/upload', [StudentRecordRequirementController::class, 'studentUpload'])
            ->middleware('throttle:10,1');
        Route::get('/student/settings/student-documents/{studentDocument}/view', [StudentRecordRequirementController::class, 'studentView']);
        Route::get('/student/settings/student-documents/{studentDocument}/download', [StudentRecordRequirementController::class, 'studentDownload']);
        Route::get('/holidays', HolidayController::class);
        Route::get('/document-types', [StudentDocumentRequestController::class, 'documentTypes']);
        Route::get('/document-requests', [StudentDocumentRequestController::class, 'index']);
        Route::post('/document-request-batches', [StudentDocumentRequestController::class, 'storeBatch']);
        Route::post('/document-requests', [StudentDocumentRequestController::class, 'store']);
        Route::get('/document-requests/{documentRequest}', [StudentDocumentRequestController::class, 'show']);
        Route::patch('/document-requests/{documentRequest}/cancel', [StudentDocumentRequestController::class, 'cancelDocumentRequest']);
    });

    Route::prefix('registrar')->middleware('role.registrar-staff')->group(function (): void {
        Route::get('/appointment-availability/settings', [AppointmentAvailabilityController::class, 'settings']);
        Route::patch('/appointment-availability/settings', [AppointmentAvailabilityController::class, 'updateSettings']);
        Route::get('/appointment-availability/calendar', [AppointmentAvailabilityController::class, 'calendar']);
        Route::put('/appointment-availability/capacity/{date}', [AppointmentAvailabilityController::class, 'updateCapacity']);
        Route::put('/appointment-availability/capacity/{date}/windows/{window}', [AppointmentAvailabilityController::class, 'updateWindowCapacity']);
        Route::put('/appointment-availability/windows/{window}/default', [AppointmentAvailabilityController::class, 'updateWindowDefault']);
        Route::apiResource('appointment-blocked-dates', RegistrarAppointmentBlockedDateController::class)
            ->only(['index', 'store', 'update', 'destroy']);
        Route::get('/dashboard', RegistrarDashboardController::class);
        Route::get('/cabinets', [RegistrarCabinetController::class, 'index']);
        Route::post('/cabinets', [RegistrarCabinetController::class, 'store']);
        Route::get('/cabinets/{cabinet}', [RegistrarCabinetController::class, 'show']);
        Route::get('/cabinet-slots/{cabinetSlot}', [RegistrarCabinetController::class, 'showSlot']);
        Route::patch('/cabinet-slots/{cabinetSlot}', [RegistrarCabinetController::class, 'updateSlot'])
            ->middleware('step-up');
        Route::match(['put', 'patch'], '/students/{student}/record-location', [RegistrarCabinetController::class, 'updateStudentLocation'])
            ->middleware('step-up');
        Route::get('/document-types', [RegistrarDocumentTypeController::class, 'index']);
        Route::post('/document-types', [RegistrarDocumentTypeController::class, 'store']);
        Route::patch('/document-types/{documentType}', [RegistrarDocumentTypeController::class, 'update']);
        Route::delete('/document-types/{documentType}', [RegistrarDocumentTypeController::class, 'destroy']);
        Route::post('/student-documents/{studentDocument}/upload', [RegistrarStudentDocumentController::class, 'upload']);
        Route::delete('/student-documents/{studentDocument}/file', [RegistrarStudentDocumentController::class, 'destroy'])
            ->middleware('step-up');
        Route::get('/document-requests', [RegistrarDocumentRequestController::class, 'index']);
        Route::get('/document-request-students', [RegistrarDocumentRequestWorkspaceController::class, 'index']);
        Route::get('/document-request-students/{student}', [RegistrarDocumentRequestWorkspaceController::class, 'show']);
        Route::get('/document-request-students/{student}/same-location', [RegistrarDocumentRequestWorkspaceController::class, 'sameLocation']);
        Route::get('/document-request-batches', [RegistrarDocumentRequestBatchController::class, 'index']);
        Route::post('/document-requests/bulk-reject', [RegistrarDocumentRequestBatchController::class, 'bulkReject']);
        Route::get('/physical-retrieval', [RegistrarPhysicalRetrievalController::class, 'index']);
        Route::get('/physical-retrieval/{physicalRetrievalTask}', [RegistrarPhysicalRetrievalController::class, 'show']);
        Route::patch('/physical-retrieval/{physicalRetrievalTask}', [RegistrarPhysicalRetrievalController::class, 'update']);
        Route::get('/document-requests/history', [RegistrarDocumentRequestController::class, 'history']);
        Route::get('/document-requests/history/export', [RegistrarDocumentRequestController::class, 'historyExport'])->middleware('throttle:10,1');
        Route::get('/document-request-activity', [RegistrarDocumentRequestController::class, 'activity']);
        Route::get('/document-requests/{documentRequest}', [RegistrarDocumentRequestController::class, 'show']);
        Route::patch('/document-requests/{documentRequest}', [RegistrarDocumentRequestController::class, 'update']);
        Route::post('/document-requests/{documentRequest}/appointment', [RegistrarDocumentRequestController::class, 'assignAppointment']);
        Route::post('/document-requests/verify-code', [RegistrarDocumentRequestController::class, 'verifyCode'])->middleware('throttle:10,1');
        Route::post('/document-requests/{documentRequest}/resend-claim-code', [RegistrarDocumentRequestController::class, 'resendClaimCode'])->middleware('throttle:3,10');
        Route::get('/appointments', [RegistrarDocumentRequestController::class, 'appointments']);
        Route::patch('/appointments/{appointment}', [RegistrarDocumentRequestController::class, 'updateAppointment']);
    });
});

require __DIR__.'/admission.php';
