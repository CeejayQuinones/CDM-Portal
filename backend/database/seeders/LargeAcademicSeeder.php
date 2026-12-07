<?php

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Academic half of the opt-in, ledger-owned large validation fixture. */
class LargeAcademicSeeder
{
    private const CAPACITY = 40;

    private const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    private const FACULTY_FIRST_NAMES = [
        'Andrea', 'Miguel', 'Camille', 'Paolo', 'Bianca', 'Gabriel', 'Isabel', 'Rafael',
        'Patricia', 'Daniel', 'Sofia', 'Vincent', 'Mariel', 'Adrian', 'Clarisse', 'Luis',
    ];

    private const FACULTY_LAST_NAMES = [
        'Santos', 'Reyes', 'Mendoza', 'Garcia', 'Bautista', 'Ramos', 'Aquino', 'Castillo',
        'Flores', 'Navarro', 'Rivera', 'Valdez', 'Mercado', 'Torres', 'Pascual', 'Salazar',
    ];

    private const TITLES = [
        'BSIT' => [
            ['Introduction to Computing', 'Computer Programming I', 'Digital Logic Fundamentals', 'Computing Mathematics'],
            ['Data Structures', 'Object-Oriented Programming', 'Database Systems', 'Networking Fundamentals'],
            ['Web Application Development', 'Software Engineering', 'Information Assurance', 'Systems Integration'],
            ['IT Capstone I', 'IT Project Management', 'Cloud Computing', 'Internship Preparation'],
        ],
        'BSCPE' => [
            ['Engineering Mathematics', 'Programming for Engineers', 'Digital Logic Design', 'Computer Engineering Fundamentals'],
            ['Circuit Analysis', 'Computer Architecture', 'Data Structures', 'Electronics'],
            ['Microprocessors', 'Embedded Systems', 'Computer Networks', 'Control Systems'],
            ['Computer Engineering Capstone', 'Robotics', 'Engineering Project Management', 'Internship Preparation'],
        ],
        'BEEd Gen' => [
            ['Foundations of Education', 'Child Development', 'Purposive Communication', 'Teaching Mathematics I'],
            ['Curriculum Development', 'Teaching Language Arts', 'Assessment of Learning', 'Educational Technology'],
            ['Teaching Science', 'Inclusive Education', 'Classroom Management', 'Elementary Research Methods'],
            ['Field Study', 'Practice Teaching', 'Action Research', 'Professional Review'],
        ],
        'BSBA HRM' => [
            ['Principles of Management', 'Business Communication', 'Fundamentals of Accounting', 'Business Mathematics'],
            ['Human Resource Management', 'Organizational Behavior', 'Business Law', 'Recruitment and Selection'],
            ['Training and Development', 'Labor Relations', 'Compensation Management', 'Business Research'],
            ['Strategic Human Resources', 'HR Analytics', 'Corporate Governance', 'Practicum Preparation'],
        ],
        'BS ENTREP' => [
            ['Entrepreneurship Fundamentals', 'Business Communication', 'Business Mathematics', 'Principles of Marketing'],
            ['Opportunity Recognition', 'Financial Management', 'Business Law', 'Product Development'],
            ['Operations Management', 'Market Research', 'Innovation Management', 'Business Model Design'],
            ['Venture Planning', 'Feasibility Study', 'Enterprise Strategy', 'Practicum Preparation'],
        ],
        'BECEd' => [
            ['Child Growth and Development', 'Foundations of Early Education', 'Creative Learning', 'Purposive Communication'],
            ['Early Literacy', 'Play-Based Learning', 'Child Observation', 'Educational Psychology'],
            ['Inclusive Early Education', 'Family and Community Engagement', 'Early Numeracy', 'Learning Assessment'],
            ['Field Study', 'Preschool Practice Teaching', 'Action Research', 'Professional Review'],
        ],
        'BECEd SCI' => [
            ['Child Development', 'Foundations of Science', 'Early Childhood Education', 'Learning Through Play'],
            ['Science for Young Learners', 'Early Numeracy', 'Child Observation', 'Curriculum Design'],
            ['Inquiry-Based Teaching', 'Environmental Science Education', 'Inclusive Education', 'Learning Assessment'],
            ['Science Field Study', 'Practice Teaching', 'Classroom Research', 'Professional Review'],
        ],
        'BTLED-ICT' => [
            ['ICT Fundamentals', 'Foundations of Education', 'Computer Systems Servicing', 'Digital Literacy'],
            ['Web Technologies', 'Instructional Design', 'Network Fundamentals', 'Assessment of Learning'],
            ['ICT Teaching Methods', 'Educational Media Production', 'Classroom Management', 'Applied Research'],
            ['ICT Field Study', 'Practice Teaching', 'Technology Project', 'Professional Review'],
        ],
        'TCP' => [
            ['Foundations of Teaching', 'Learner Development', 'Instructional Planning', 'Assessment of Learning'],
        ],
    ];

    private const SUBJECT_PREFIXES = [
        'BSIT' => 'IT', 'BSCPE' => 'CP', 'BEEd Gen' => 'EG',
        'BSBA HRM' => 'HR', 'BS ENTREP' => 'EN', 'BECEd' => 'EC',
        'BECEd SCI' => 'ES', 'BTLED-ICT' => 'LI', 'TCP' => 'TC',
    ];

    /** @param Collection<int, int> $studentIds */
    public function seed(Collection $studentIds, CarbonImmutable $now): string
    {
        $year = DB::table('academic_years')->where('status', 'active')->orderByDesc('id')->first();
        $semester = DB::table('semesters')->where('semester_name', 'First Semester')->where('status', 'active')->first();
        $registrar = DB::table('registrar_staff')->join('users', 'users.id', '=', 'registrar_staff.user_id')
            ->where('users.status', 'active')->value('users.id');
        if (! $year || ! $semester || ! $registrar) {
            throw new LogicException('The large academic fixture requires an active year, First Semester, and active Registrar Staff. Run DatabaseSeeder first.');
        }

        $courses = DB::table('courses')->join('curriculums', 'curriculums.course_id', '=', 'courses.id')
            ->where('courses.status', 'active')->where('curriculums.status', 'active')
            ->whereIn('courses.course_code', ValidationProgramCatalog::codes())
            ->orderBy('courses.id')->orderByDesc('curriculums.effective_year')
            ->get(['courses.id as course_id', 'courses.course_code', 'courses.department_id', 'curriculums.id as curriculum_id'])
            ->unique('course_id')->keyBy('course_id');
        if ($courses->count() !== count(self::TITLES)) {
            throw new LogicException('The large academic fixture requires all nine active validation program curriculums.');
        }

        $students = collect();
        foreach ($studentIds->chunk(500) as $chunk) {
            $students = $students->merge(DB::table('students')->join('users', 'users.id', '=', 'students.user_id')
                ->whereIn('students.id', $chunk->all())->orderBy('students.id')
                ->get(['students.id', 'students.user_id', 'students.student_number', 'students.course_id', 'students.curriculum_id', 'students.year_level',
                    'students.student_status', 'users.status as account_status']));
        }
        if ($students->count() !== LargeDatasetSeeder::STUDENT_COUNT) {
            throw new LogicException('Academic fixture did not receive the complete generated student population.');
        }

        $subjectIds = $this->subjects($courses, (int) $semester->id, $now);
        $professors = $this->professors($courses, $now);
        $periodId = $this->period((int) $year->id, (int) $semester->id, (int) $registrar, $now);
        $this->gradePeriod((int) $year->id, (int) $semester->id, (int) $registrar, $now);
        $enrolled = 0;
        $sectionsCreated = 0;
        $assignmentsCreated = 0;

        foreach ($students->groupBy(fn ($student) => $student->course_id.':'.$student->year_level) as $group) {
            $sample = $group->first();
            $course = $courses[$sample->course_id] ?? null;
            if (! $course || ! isset(self::TITLES[$course->course_code][$sample->year_level - 1])) {
                throw new LogicException('A generated student has no matching active curriculum or year-level catalog.');
            }
            $eligible = $group->filter(fn ($student) => $student->account_status === 'active'
                && in_array($student->student_status, ['regular', 'irregular'], true)
                && (int) $student->curriculum_id === (int) $course->curriculum_id)->values();
            $finalized = $eligible->filter(fn ($student, $index) => $index % 40 < 37)->values();
            $sectionCount = max(1, (int) ceil($finalized->count() / self::CAPACITY));
            $sections = [];
            for ($sectionIndex = 0; $sectionIndex < $sectionCount; $sectionIndex++) {
                $name = sprintf('%s-%dV%02d', Str::upper(Str::slug($course->course_code)), $sample->year_level, $sectionIndex + 1);
                $this->assertUnused('sections', ['course_id' => $course->course_id,
                    'academic_year_id' => $year->id, 'semester_id' => $semester->id, 'section_name' => $name]);
                $sectionId = DB::table('sections')->insertGetId([
                    'course_id' => $course->course_id, 'academic_year_id' => $year->id,
                    'semester_id' => $semester->id, 'section_name' => $name,
                    'year_level' => $sample->year_level, 'capacity' => self::CAPACITY,
                    'status' => 'open', 'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->track('sections', $sectionId, $now);
                $sectionsCreated++;
                $assignments = [];
                foreach ($subjectIds[$course->course_code][$sample->year_level] as $subjectIndex => $subjectId) {
                    $professor = $professors[$course->course_code][$sample->year_level][$subjectIndex];
                    $day = self::DAYS[($subjectIndex + intdiv($sectionIndex, 3)) % count(self::DAYS)];
                    $start = sprintf('%02d:00:00', 8 + 3 * ($sectionIndex % 3));
                    $end = sprintf('%02d:00:00', 11 + 3 * ($sectionIndex % 3));
                    $room = sprintf('VAL-%s-%d-%02d', Str::upper(Str::slug($course->course_code)), $sample->year_level, $sectionIndex + 1);
                    $published = $sectionIndex % 7 !== 0;
                    $assignmentId = DB::table('section_subjects')->insertGetId([
                        'section_id' => $sectionId, 'subject_id' => $subjectId,
                        'professor_id' => $professor['id'], 'day' => $day,
                        'start_time' => $start, 'end_time' => $end, 'room' => $room,
                        'published_snapshot' => $published ? json_encode(['professor_id' => $professor['id'],
                            'meetings' => [['day' => $day, 'start_time' => $start, 'end_time' => $end, 'room' => $room]]], JSON_THROW_ON_ERROR) : null,
                        'published_at' => $published ? $now : null,
                        'published_by' => $published ? $registrar : null,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $this->track('section_subjects', $assignmentId, $now);
                    $meetingId = DB::table('section_subject_meetings')->insertGetId([
                        'section_subject_id' => $assignmentId, 'day' => $day,
                        'start_time' => $start, 'end_time' => $end, 'room' => $room,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $this->track('section_subject_meetings', $meetingId, $now);
                    $assignments[$subjectId] = ['id' => $assignmentId, 'professor_id' => $professor['id']];
                    $assignmentsCreated++;
                }
                $sections[] = ['id' => $sectionId, 'assignments' => $assignments];
            }

            $enrolledForGroup = 0;
            foreach ($eligible as $index => $student) {
                $scenario = $index % 40;
                $status = $scenario < 37 ? 'enrolled' : ($scenario === 37 ? 'approved' : ($scenario === 38 ? 'submitted' : 'draft'));
                $section = $status === 'enrolled' ? $sections[intdiv($enrolledForGroup, self::CAPACITY)] : null;
                if ($status === 'enrolled') {
                    $enrolledForGroup++;
                }
                $enrollmentId = null;
                if ($section) {
                    $enrollmentId = DB::table('enrollments')->insertGetId([
                        'student_id' => $student->id, 'section_id' => $section['id'],
                        'academic_year_id' => $year->id, 'semester_id' => $semester->id,
                        'enrollment_date' => $now->toDateString(), 'status' => 'enrolled',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $this->track('enrollments', $enrollmentId, $now);
                    $enrolled++;
                }
                $applicationId = DB::table('enrollment_applications')->insertGetId([
                    'student_id' => $student->id, 'owner_user_id' => $student->user_id, 'period_id' => $periodId,
                    'academic_year_id' => $year->id, 'semester_id' => $semester->id,
                    'course_id' => $student->course_id, 'curriculum_id' => $student->curriculum_id,
                    'year_level' => $student->year_level,
                    'classification' => $student->student_status === 'irregular' ? 'irregular' : 'regular',
                    'status' => $status, 'section_id' => $section['id'] ?? null,
                    'enrollment_id' => $enrollmentId,
                    'submitted_at' => $status === 'draft' ? null : $now,
                    'reviewed_at' => in_array($status, ['approved', 'enrolled'], true) ? $now : null,
                    'reviewed_by' => in_array($status, ['approved', 'enrolled'], true) ? $registrar : null,
                    'load_reviewed_at' => $status === 'enrolled' ? $now : null,
                    'load_reviewed_by' => $status === 'enrolled' ? $registrar : null,
                    'finalized_at' => $status === 'enrolled' ? $now : null,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->track('enrollment_applications', $applicationId, $now);
                if ($status === 'draft') {
                    continue;
                }
                foreach ($subjectIds[$course->course_code][$student->year_level] as $subjectId) {
                    $assignment = $section['assignments'][$subjectId] ?? null;
                    $selectionId = DB::table('enrollment_application_subjects')->insertGetId([
                        'application_id' => $applicationId, 'subject_id' => $subjectId,
                        'section_subject_id' => $assignment['id'] ?? null,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $this->track('enrollment_application_subjects', $selectionId, $now);
                    if (! $enrollmentId) {
                        continue;
                    }
                    $loadId = DB::table('enrollment_subjects')->insertGetId([
                        'enrollment_id' => $enrollmentId, 'subject_id' => $subjectId,
                        'section_subject_id' => $assignment['id'], 'professor_id' => $assignment['professor_id'],
                        'subject_status' => 'enrolled', 'remarks' => 'In Progress',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $this->track('enrollment_subjects', $loadId, $now);
                }
            }
        }

        $petitionSummary = $this->petitions($students, $courses, $subjectIds, $periodId, $year, $semester, (int) $registrar, $now);

        $professorCount = DB::table('generated_data_records')->where('dataset_key', LargeDatasetSeeder::DATASET_KEY)
            ->where('record_type', 'professors')->count();

        return sprintf('Academic validation fixture: %s enrolled Students in %s Sections, %s scheduled Subjects, %s Professors across ICS, ITE and IBE; %s.',
            number_format($enrolled), number_format($sectionsCreated), number_format($assignmentsCreated), number_format($professorCount), $petitionSummary);
    }

    private function petitions(Collection $students, Collection $courses, array $subjectIds, int $periodId, object $year, object $semester, int $registrar, CarbonImmutable $now): string
    {
        $priorYear = DB::table('academic_years')->where('start_date', '<', $year->start_date)
            ->orderByDesc('start_date')->first();
        if (! $priorYear) {
            throw new LogicException('A prior academic year is required for retake petition examples.');
        }

        $byCode = $courses->keyBy('course_code');
        $requestStatuses = ['pending', 'endorsed', 'declined'];
        $openingSubjects = [
            'BSIT' => ['VALPIT01', 'Applied Data Analytics'],
            'BEEd Gen' => ['VALPEG01', 'Inclusive Learning Workshop'],
            'BSBA HRM' => ['VALPHR01', 'Small Business Taxation'],
        ];
        $openingCount = 0;
        foreach ($openingSubjects as $code => [$subjectCode, $title]) {
            $course = $byCode[$code];
            $this->assertUnused('subjects', ['curriculum_id' => $course->curriculum_id, 'subject_code' => $subjectCode]);
            $subjectId = DB::table('subjects')->insertGetId([
                'curriculum_id' => $course->curriculum_id, 'semester_id' => $semester->id,
                'subject_code' => $subjectCode, 'subject_name' => $title,
                'year_level' => 2, 'units' => 3, 'lecture_hours' => 3, 'laboratory_hours' => 0,
                'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->track('subjects', $subjectId, $now);
            $petitioners = $students->filter(fn ($student) => (int) $student->course_id === (int) $course->course_id
                && (int) $student->curriculum_id === (int) $course->curriculum_id
                && (int) $student->year_level >= 2
                && $student->account_status === 'active'
                && in_array($student->student_status, ['regular', 'irregular'], true))
                ->take(3)->values();
            if ($petitioners->count() !== 3) {
                throw new LogicException("No accessible petition samples for {$code}.");
            }
            foreach ($petitioners as $index => $student) {
                $this->insertPetition($student, $subjectId, $periodId, 'opening', $requestStatuses[$index],
                    null, null, $registrar, $now);
                $openingCount++;
            }
        }

        $retakePrograms = ['BSIT', 'BSCPE', 'BEEd Gen', 'BECEd', 'BSBA HRM', 'BS ENTREP'];
        $retakeCount = 0;
        foreach ($retakePrograms as $index => $code) {
            $course = $byCode[$code];
            $student = $students->first(fn ($candidate) => (int) $candidate->course_id === (int) $course->course_id
                && (int) $candidate->curriculum_id === (int) $course->curriculum_id
                && (int) $candidate->year_level >= 2 && $candidate->account_status === 'active'
                && in_array($candidate->student_status, ['regular', 'irregular'], true));
            if (! $student) {
                throw new LogicException("No retake petition sample for {$code}.");
            }
            $subjectId = $subjectIds[$code][1][0];
            $subject = DB::table('subjects')->where('id', $subjectId)->first(['subject_code', 'subject_name']);
            $gradeId = $this->insertHistoricalGrade($student, $subjectId, $subject, $priorYear->id,
                $semester->id, 'Failed', 'verified', $registrar, $now);
            $this->insertPetition($student, $subjectId, $periodId, 'retake', $requestStatuses[$index % 3],
                'verified_historical', $gradeId, $registrar, $now);
            $retakeCount++;
        }

        // Keep one verified failure unpetitioned so a student can exercise the
        // actual retake submission flow, not only inspect pre-existing requests.
        $informationTechnology = $byCode['BSIT'];
        $submissionStudent = $students->first(fn ($candidate) => (int) $candidate->course_id === (int) $informationTechnology->course_id
            && (int) $candidate->curriculum_id === (int) $informationTechnology->curriculum_id
            && (int) $candidate->year_level >= 2 && $candidate->account_status === 'active'
            && in_array($candidate->student_status, ['regular', 'irregular'], true));
        if (! $submissionStudent) {
            throw new LogicException('No student is available for the retake submission example.');
        }
        $submissionSubjectId = $subjectIds['BSIT'][1][1];
        $submissionSubject = DB::table('subjects')->where('id', $submissionSubjectId)->first(['subject_code', 'subject_name']);
        $this->insertHistoricalGrade($submissionStudent, $submissionSubjectId, $submissionSubject, $priorYear->id,
            $semester->id, 'Failed', 'verified', $registrar, $now);

        // Negative examples for the student eligibility screen: passed work and
        // an unverified failure must never appear as retake choices.
        $engineering = $byCode['BSCPE'];
        $excluded = $students->filter(fn ($student) => (int) $student->course_id === (int) $engineering->course_id
            && (int) $student->year_level >= 3 && $student->account_status === 'active')
            ->take(2)->values();
        if ($excluded->count() !== 2) {
            throw new LogicException('Two BSCPE students are required for grade eligibility examples.');
        }
        $subjectId = $subjectIds['BSCPE'][1][0];
        $subject = DB::table('subjects')->where('id', $subjectId)->first(['subject_code', 'subject_name']);
        $this->insertHistoricalGrade($excluded[0], $subjectId, $subject, $priorYear->id,
            $semester->id, 'Passed', 'verified', $registrar, $now);
        $this->insertHistoricalGrade($excluded[1], $subjectId, $subject, $priorYear->id,
            $semester->id, 'Failed', 'pending', $registrar, $now);

        return "{$openingCount} opening petitions, {$retakeCount} retake petitions, 1 unpetitioned retake opportunity, and 2 grade eligibility controls";
    }

    private function insertHistoricalGrade(object $student, int $subjectId, object $subject, int $yearId, int $semesterId, string $result, string $verification, int $registrar, CarbonImmutable $now): int
    {
        $id = DB::table('historical_grade_records')->insertGetId([
            'student_id' => $student->id, 'academic_year_id' => $yearId, 'semester_id' => $semesterId,
            'curriculum_id' => $student->curriculum_id, 'subject_id' => $subjectId,
            'subject_code' => $subject->subject_code, 'subject_name' => $subject->subject_name,
            'credited_units' => $result === 'Passed' ? 3 : 0,
            'final_grade' => $result === 'Passed' ? '1.75' : '5.00',
            'official_result' => $result, 'source_type' => 'manual',
            'source_reference' => 'IT validation academic-history sample',
            'verification_status' => $verification, 'entered_by' => $registrar,
            'verified_by' => $verification === 'verified' ? $registrar : null,
            'verified_at' => $verification === 'verified' ? $now : null,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->track('historical_grade_records', $id, $now);

        return $id;
    }

    private function insertPetition(object $student, int $subjectId, int $periodId, string $type, string $status, ?string $failureSource, ?int $failureId, int $registrar, CarbonImmutable $now): void
    {
        $id = DB::table('enrollment_subject_petitions')->insertGetId([
            'student_id' => $student->id, 'subject_id' => $subjectId,
            'enrollment_period_id' => $periodId, 'petition_type' => $type,
            'failure_source_type' => $failureSource, 'failure_source_id' => $failureId,
            'status' => $status,
            'reason' => $type === 'retake' ? 'I would like to repeat this subject after my prior result.' : 'I need this subject for my curriculum plan.',
            'review_note' => $status === 'pending' ? null : ($status === 'endorsed'
                ? 'Supported for academic planning; scheduling and enrollment remain separate.'
                : 'Not approved for this offering plan; consult the academic office.'),
            'reviewed_by' => $status === 'pending' ? null : $registrar,
            'reviewed_at' => $status === 'pending' ? null : $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->track('enrollment_subject_petitions', $id, $now);
    }

    private function subjects(Collection $courses, int $semesterId, CarbonImmutable $now): array
    {
        $catalog = [];
        foreach ($courses as $course) {
            $short = self::SUBJECT_PREFIXES[$course->course_code];
            foreach (self::TITLES[$course->course_code] as $yearIndex => $titles) {
                foreach ($titles as $subjectIndex => $title) {
                    $code = sprintf('VAL%s%d%02d', $short, $yearIndex + 1, $subjectIndex + 1);
                    $this->assertUnused('subjects', ['curriculum_id' => $course->curriculum_id, 'subject_code' => $code]);
                    $id = DB::table('subjects')->insertGetId([
                        'curriculum_id' => $course->curriculum_id, 'semester_id' => $semesterId,
                        'subject_code' => $code, 'subject_name' => $title,
                        'year_level' => $yearIndex + 1, 'units' => 3,
                        'lecture_hours' => in_array($course->course_code, ['BSIT', 'BSCPE', 'BTLED-ICT'], true) ? 2 : 3,
                        'laboratory_hours' => in_array($course->course_code, ['BSIT', 'BSCPE', 'BTLED-ICT'], true) ? 1 : 0,
                        'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $this->track('subjects', $id, $now);
                    $catalog[$course->course_code][$yearIndex + 1][$subjectIndex] = $id;
                }
            }
        }

        return $catalog;
    }

    private function professors(Collection $courses, CarbonImmutable $now): array
    {
        $roleId = DB::table('roles')->where('role_name', 'Professor')->value('id');
        if (! $roleId) {
            throw new LogicException('Professor role is required for the large academic fixture.');
        }
        $password = LargeDatasetSeeder::validationPassword();
        $professors = [];
        $sequence = 0;
        foreach ($courses as $course) {
            foreach (self::TITLES[$course->course_code] as $yearIndex => $titles) {
                $year = $yearIndex + 1;
                foreach (array_keys($titles) as $subjectIndex) {
                    $sequence++;
                    $username = sprintf('val.fac.%03d', $sequence);
                    $email = LargeDatasetSeeder::validationEmail(sprintf('fac%03d', $sequence))
                        ?? sprintf('faculty%03d@example.test', $sequence);
                    $employeeNumber = sprintf('VAL-FAC-%03d', $sequence);
                    $this->assertUnused('users', ['username' => $username]);
                    $this->assertUnused('user_profiles', ['email' => $email]);
                    $this->assertUnused('professors', ['employee_number' => $employeeNumber]);
                    $userId = DB::table('users')->insertGetId([
                        'username' => $username,
                        'password' => $password,
                        'role_id' => $roleId,
                        'status' => 'active', 'is_first_login' => true, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $this->track('faculty_user', $userId, $now);
                    $firstName = self::FACULTY_FIRST_NAMES[($sequence - 1) % 16];
                    $lastName = self::FACULTY_LAST_NAMES[intdiv($sequence - 1, 16) % count(self::FACULTY_LAST_NAMES)];
                    $profileId = DB::table('user_profiles')->insertGetId([
                        'user_id' => $userId, 'first_name' => $firstName, 'last_name' => $lastName,
                        'gender' => 'Prefer not to say', 'email' => $email, 'nationality' => 'Filipino',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $this->track('user_profiles', $profileId, $now);
                    $professorId = DB::table('professors')->insertGetId([
                        'user_id' => $userId, 'user_profile_id' => $profileId,
                        'department_id' => $course->department_id,
                        'employee_number' => $employeeNumber, 'position' => 'Instructor',
                        'specialization' => self::TITLES[$course->course_code][$year - 1][$subjectIndex],
                        'employment_status' => 'full_time', 'status' => 'active',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $this->track('professors', $professorId, $now);
                    $professors[$course->course_code][$year][$subjectIndex] = ['id' => $professorId, 'user_id' => $userId];
                }
            }
        }

        return $professors;
    }

    private function period(int $yearId, int $semesterId, int $registrarId, CarbonImmutable $now): int
    {
        $existing = DB::table('enrollment_periods')->where('academic_year_id', $yearId)->where('semester_id', $semesterId)->first();
        if ($existing) {
            if (! $existing->enabled || $existing->opens_at > $now || $existing->closes_at <= $now) {
                throw new LogicException('The existing enrollment period is not open; the validation seeder will not change it.');
            }

            return (int) $existing->id;
        }
        $id = DB::table('enrollment_periods')->insertGetId([
            'academic_year_id' => $yearId, 'semester_id' => $semesterId,
            'opens_at' => $now->subDays(30), 'closes_at' => $now->addDays(90), 'enabled' => true,
            'document_requirements' => json_encode(['regular' => [], 'irregular' => [], 'transferee' => [], 'returnee' => []], JSON_THROW_ON_ERROR),
            'created_by' => $registrarId, 'updated_by' => $registrarId,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->track('enrollment_periods', $id, $now);

        return $id;
    }

    private function gradePeriod(int $yearId, int $semesterId, int $registrarId, CarbonImmutable $now): void
    {
        if (DB::table('grade_period_schedules')->where('academic_year_id', $yearId)->where('semester_id', $semesterId)->exists()) {
            return;
        }
        $id = DB::table('grade_period_schedules')->insertGetId([
            'academic_year_id' => $yearId, 'semester_id' => $semesterId,
            'midterm_opens_at' => $now->subDays(30), 'midterm_deadline' => $now->addDays(30),
            'finals_opens_at' => $now->addDays(31), 'finals_deadline' => $now->addDays(90),
            'status' => 'active', 'created_by' => $registrarId, 'updated_by' => $registrarId,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->track('grade_period_schedules', $id, $now);
    }

    private function assertUnused(string $table, array $identity): void
    {
        if (DB::table($table)->where($identity)->exists()) {
            throw new LogicException('Large academic fixture identity already exists in '.$table.'; no existing record will be overwritten.');
        }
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
