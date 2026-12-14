<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SeedCapstonePresentationRecords extends Command
{
    private const DATASET = 'capstone-presentation-20261215';

    protected $signature = 'portal:seed-capstone-presentation {--apply : Create the presentation records after preflight} {--credentials= : Absolute private path for generated account credentials} {--student-email= : Optional inbox for unique student plus-addresses}';

    protected $description = 'Guarded, ledger-tracked presentation records for the live Student Management walkthrough';

    public function handle(): int
    {
        try {
            $database = DB::selectOne('SELECT DATABASE() AS name')->name;
            if (! in_array($database, ['cdm_portal', 'cdm_portal_restore_d31e72d_20261215'], true)) {
                throw new RuntimeException('Database guard failed.');
            }
            if (DB::table('generated_data_records')->where('dataset_key', self::DATASET)->exists()) {
                throw new RuntimeException('Presentation dataset already exists; refusing to duplicate it.');
            }

            $students = $this->students();
            $professors = $this->professors();
            $courses = DB::table('courses')->whereIn('course_code', ['BSIT', 'BSCS', 'BSBA'])
                ->where('status', 'active')->get()->keyBy('course_code');
            $curricula = DB::table('curriculums')->whereIn('course_id', $courses->pluck('id'))
                ->where('status', 'active')->get()->keyBy('course_id');
            $year = DB::table('academic_years')->where('school_year', '2026-2027')->where('status', 'active')->first();
            $semester = DB::table('semesters')->where('semester_name', 'Second Semester')->where('status', 'active')->first();
            $roles = DB::table('roles')->whereIn('role_name', ['Student', 'Professor'])->pluck('id', 'role_name');
            $departments = DB::table('departments')->whereIn('department_code', ['ICS', 'IBE'])->pluck('id', 'department_code');
            $documentTypes = DB::table('document_types')->whereIn('document_name', ['Birth Certificate', 'Form 137'])
                ->where('status', 'active')->pluck('id', 'document_name');
            $slot = DB::table('cabinet_slots')->where('id', 1)->first();
            $registrarId = DB::table('users as u')->join('roles as r', 'r.id', '=', 'u.role_id')
                ->where('r.role_name', 'Registrar Staff')->where('u.status', 'active')->value('u.id');

            if ($courses->count() !== 3 || $curricula->count() !== 3 || ! $year || ! $semester
                || $roles->count() !== 2 || $departments->count() !== 2 || $documentTypes->count() !== 2
                || ! $slot || ! $registrarId) {
                throw new RuntimeException('A required live catalog, registrar, or cabinet slot is missing.');
            }
            if ($slot->capacity !== null && DB::table('student_record_locations')
                ->where('cabinet_slot_id', $slot->id)->count() + 7 > $slot->capacity) {
                throw new RuntimeException('Presentation paper files would exceed cabinet-slot capacity.');
            }

            $numbers = array_map(fn (int $n): string => sprintf('26-97%03d', $n + 1), array_keys($students));
            $usernames = array_merge($numbers, array_column($professors, 'username'));
            $studentInbox = trim((string) $this->option('student-email'));
            if ($studentInbox !== '' && ! filter_var($studentInbox, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('The student inbox must be a valid email address.');
            }
            $studentEmails = array_map(function (string $number) use ($studentInbox): string {
                if ($studentInbox === '') {
                    return $number.'@students.example';
                }
                [$local, $domain] = explode('@', $studentInbox, 2);

                return $local.'+cdm'.substr($number, 3).'@'.$domain;
            }, $numbers);
            if (DB::table('students')->whereIn('student_number', $numbers)->exists()
                || DB::table('users')->whereIn('username', $usernames)->exists()
                || DB::table('user_profiles')->whereIn('email', $studentEmails)->exists()
                || DB::table('professors')->whereIn('employee_number', ['CDM-2026-771', 'CDM-2026-772'])->exists()) {
                throw new RuntimeException('A reserved presentation identity is already in use.');
            }

            foreach (['BSIT-1B', 'BSCS-1B', 'BSBA-1A'] as $sectionName) {
                if (DB::table('sections')->where('academic_year_id', $year->id)
                    ->where('semester_id', $semester->id)->where('section_name', $sectionName)->exists()) {
                    throw new RuntimeException("Section {$sectionName} already exists.");
                }
            }

            $subjects = [
                ['course' => 'BSIT', 'code' => 'IT103', 'name' => 'Web Systems and Technologies', 'units' => 3.0],
                ['course' => 'BSIT', 'code' => 'IT104', 'name' => 'Data Structures and Algorithms', 'units' => 3.0],
                ['course' => 'BSCS', 'code' => 'CS101', 'name' => 'Fundamentals of Programming', 'units' => 3.0],
                ['course' => 'BSBA', 'code' => 'BA101', 'name' => 'Principles of Management', 'units' => 3.0],
            ];
            foreach ($subjects as $subject) {
                if (DB::table('subjects')->where('curriculum_id', $curricula[$courses[$subject['course']]->id]->id)
                    ->where('subject_code', $subject['code'])->exists()) {
                    throw new RuntimeException("Subject {$subject['code']} already exists.");
                }
            }

            $this->info("Target: {$database}; 10 students, 2 professors, 3 sections, 4 subjects, paper-file and document tracking.");
            if (! $this->option('apply')) {
                $this->comment('Dry run only. Pass --apply and --credentials=/absolute/private/path to create records.');

                return self::SUCCESS;
            }

            $credentialPath = $this->option('credentials');
            if (! is_string($credentialPath) || ! str_starts_with($credentialPath, '/')
                || str_contains($credentialPath, '/public/') || file_exists($credentialPath)
                || ! is_dir(dirname($credentialPath)) || ! is_writable(dirname($credentialPath))) {
                throw new RuntimeException('Use a new absolute credentials path outside public storage.');
            }

            $credentials = [];
            foreach ($usernames as $username) {
                $credentials[$username] = bin2hex(random_bytes(16));
            }
            $professorLogins = [];
            foreach ($professors as $person) {
                $professorLogins[$person['username']] = Str::slug($person['first'].'.'.$person['last']).'@faculty.example';
            }
            $handle = fopen($credentialPath, 'x');
            if ($handle === false) {
                throw new RuntimeException('Could not create credentials file.');
            }
            chmod($credentialPath, 0600);
            fwrite($handle, "login_identifier,password\n");
            foreach ($credentials as $username => $password) {
                fwrite($handle, ($professorLogins[$username] ?? $username).",{$password}\n");
            }
            fclose($handle);

            try {
                DB::transaction(function () use ($students, $professors, $courses, $curricula, $year, $semester, $roles,
                    $departments, $documentTypes, $slot, $registrarId, $subjects, $numbers, $studentEmails, $credentials): void {
                    $now = now();
                    $track = function (string $type, int $id) use ($now): void {
                        DB::table('generated_data_records')->insert([
                            'dataset_key' => self::DATASET, 'record_type' => $type, 'record_id' => $id,
                            'record_created_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                        ]);
                    };
                    $makePerson = function (array $person, string $username, int $roleId, string $email) use ($now, $credentials, $track): array {
                        $userId = DB::table('users')->insertGetId([
                            'username' => $username, 'password' => Hash::make($credentials[$username]),
                            'role_id' => $roleId, 'status' => 'active', 'is_first_login' => true,
                            'created_at' => $now, 'updated_at' => $now,
                        ]);
                        $track('user', $userId);
                        $profileId = DB::table('user_profiles')->insertGetId([
                            'user_id' => $userId, 'first_name' => $person['first'], 'last_name' => $person['last'],
                            'gender' => $person['gender'], 'birth_date' => $person['birth'],
                            'email' => $email, 'contact_number' => $person['contact'] ?? null,
                            'address' => 'Rodriguez, Rizal', 'nationality' => 'Filipino',
                            'created_at' => $now, 'updated_at' => $now,
                        ]);
                        $track('user_profile', $profileId);

                        return [$userId, $profileId];
                    };

                    $professorIds = [];
                    foreach ($professors as $person) {
                        [$userId, $profileId] = $makePerson($person, $person['username'], $roles['Professor'],
                            Str::slug($person['first'].'.'.$person['last']).'@faculty.example');
                        $id = DB::table('professors')->insertGetId([
                            'user_id' => $userId, 'user_profile_id' => $profileId,
                            'department_id' => $departments[$person['department']],
                            'employee_number' => $person['employee'], 'position' => 'Instructor',
                            'specialization' => $person['specialization'], 'employment_status' => 'full_time',
                            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                        ]);
                        $track('professor', $id);
                        $professorIds[$person['department']] = $id;
                    }

                    $sectionNames = ['BSIT' => 'BSIT-1B', 'BSCS' => 'BSCS-1B', 'BSBA' => 'BSBA-1A'];
                    $sectionIds = [];
                    foreach ($sectionNames as $code => $name) {
                        $id = DB::table('sections')->insertGetId([
                            'course_id' => $courses[$code]->id, 'curriculum_id' => $curricula[$courses[$code]->id]->id,
                            'academic_year_id' => $year->id, 'semester_id' => $semester->id,
                            'section_name' => $name, 'year_level' => 1,
                            'adviser_id' => $professorIds[$code === 'BSBA' ? 'IBE' : 'ICS'],
                            'capacity' => 40, 'status' => 'open', 'created_at' => $now, 'updated_at' => $now,
                        ]);
                        $track('section', $id);
                        $sectionIds[$code] = $id;
                    }

                    $subjectIds = [];
                    foreach ($subjects as $subject) {
                        $code = $subject['course'];
                        $professorId = $professorIds[$code === 'BSBA' ? 'IBE' : 'ICS'];
                        $id = DB::table('subjects')->insertGetId([
                            'curriculum_id' => $curricula[$courses[$code]->id]->id, 'semester_id' => $semester->id,
                            'subject_code' => $subject['code'], 'subject_name' => $subject['name'],
                            'year_level' => 1, 'units' => $subject['units'], 'lecture_hours' => 3,
                            'laboratory_hours' => 0, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                        ]);
                        $track('subject', $id);
                        $assignmentId = DB::table('section_subjects')->insertGetId([
                            'section_id' => $sectionIds[$code], 'subject_id' => $id, 'professor_id' => $professorId,
                            'created_at' => $now, 'updated_at' => $now,
                        ]);
                        $track('section_subject', $assignmentId);
                        $subjectIds[$code][] = [$id, $professorId, $assignmentId];
                    }

                    foreach ($students as $index => $person) {
                        $number = $numbers[$index];
                        [$userId, $profileId] = $makePerson($person, $number, $roles['Student'], $studentEmails[$index]);
                        $code = $person['course'];
                        $studentId = DB::table('students')->insertGetId([
                            'user_id' => $userId, 'user_profile_id' => $profileId,
                            'course_id' => $courses[$code]->id, 'curriculum_id' => $curricula[$courses[$code]->id]->id,
                            'student_number' => $number, 'admission_date' => $person['admitted'],
                            'year_level' => $person['level'], 'student_status' => $person['status'],
                            'created_at' => $now, 'updated_at' => $now,
                        ]);
                        $track('student', $studentId);

                        if ($index < 7) {
                            $locationId = DB::table('student_record_locations')->insertGetId([
                                'student_id' => $studentId, 'cabinet_slot_id' => $slot->id,
                                'assigned_at' => $now, 'remarks' => 'Registrar paper file',
                                'created_at' => $now, 'updated_at' => $now,
                            ]);
                            $track('student_record_location', $locationId);
                        }
                        if ($index !== 8) {
                            foreach (['Birth Certificate', 'Form 137'] as $name) {
                                $received = $index % 3 === 0 || $name === 'Birth Certificate';
                                $documentId = DB::table('student_documents')->insertGetId([
                                    'student_id' => $studentId, 'document_type_id' => $documentTypes[$name],
                                    'availability_status' => 'missing', 'verification_status' => 'pending',
                                    'physical_copy_status' => $received ? 'submitted' : 'required',
                                    'physical_copy_requirement_source' => 'registrar',
                                    'physical_copy_required_at' => $now,
                                    'physical_copy_received_at' => $received ? $now : null,
                                    'physical_copy_required_by_user_id' => $registrarId,
                                    'physical_copy_received_by_user_id' => $received ? $registrarId : null,
                                    'submitted_date' => $received ? $now->toDateString() : null,
                                    'remarks' => $received ? 'Paper copy received by Registrar' : 'Paper copy pending',
                                    'created_at' => $now, 'updated_at' => $now,
                                ]);
                                $track('student_document', $documentId);
                            }
                        }

                        if ($index < 6) {
                            $enrollmentId = DB::table('enrollments')->insertGetId([
                                'student_id' => $studentId, 'section_id' => $sectionIds[$code],
                                'academic_year_id' => $year->id, 'semester_id' => $semester->id,
                                'enrollment_date' => $now->toDateString(), 'status' => 'enrolled',
                                'created_at' => $now, 'updated_at' => $now,
                            ]);
                            $track('enrollment', $enrollmentId);
                            foreach ($subjectIds[$code] as [$subjectId, $professorId, $assignmentId]) {
                                $enrollmentSubjectId = DB::table('enrollment_subjects')->insertGetId([
                                    'enrollment_id' => $enrollmentId, 'subject_id' => $subjectId,
                                    'professor_id' => $professorId, 'section_subject_id' => $assignmentId,
                                    'subject_status' => 'enrolled',
                                    'remarks' => 'In Progress', 'created_at' => $now, 'updated_at' => $now,
                                ]);
                                $track('enrollment_subject', $enrollmentSubjectId);
                            }
                        }
                    }
                }, 3);
            } catch (Throwable $e) {
                unlink($credentialPath);
                throw $e;
            }

            $this->info('Presentation records created. Credentials are stored only at '.$credentialPath);

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function students(): array
    {
        return [
            ['first' => 'Rafael', 'last' => 'Santos', 'gender' => 'Male', 'birth' => '2006-03-12', 'contact' => null, 'course' => 'BSIT', 'status' => 'regular', 'level' => 1, 'admitted' => '2026-08-15'],
            ['first' => 'Mikaela', 'last' => 'Reyes', 'gender' => 'Female', 'birth' => '2005-11-04', 'contact' => null, 'course' => 'BSCS', 'status' => 'regular', 'level' => 1, 'admitted' => '2026-08-15'],
            ['first' => 'Adrian', 'last' => 'Mercado', 'gender' => 'Male', 'birth' => '2005-07-23', 'contact' => null, 'course' => 'BSBA', 'status' => 'regular', 'level' => 1, 'admitted' => '2026-08-16'],
            ['first' => 'Bianca', 'last' => 'Navarro', 'gender' => 'Female', 'birth' => '2004-02-18', 'contact' => null, 'course' => 'BSIT', 'status' => 'irregular', 'level' => 2, 'admitted' => '2025-08-12'],
            ['first' => 'Daniel', 'last' => 'Bautista', 'gender' => 'Male', 'birth' => '2005-09-30', 'contact' => null, 'course' => 'BSCS', 'status' => 'regular', 'level' => 1, 'admitted' => '2026-08-17'],
            ['first' => 'Camille', 'last' => 'Villanueva', 'gender' => 'Female', 'birth' => '2004-06-08', 'contact' => null, 'course' => 'BSBA', 'status' => 'irregular', 'level' => 2, 'admitted' => '2025-08-13'],
            ['first' => 'Paolo', 'last' => 'Dela Cruz', 'gender' => 'Male', 'birth' => '2002-12-17', 'contact' => null, 'course' => 'BSIT', 'status' => 'graduated', 'level' => 4, 'admitted' => '2022-08-10'],
            ['first' => 'Andrea', 'last' => 'Flores', 'gender' => 'Female', 'birth' => '2004-04-21', 'contact' => null, 'course' => 'BSCS', 'status' => 'transferred', 'level' => 2, 'admitted' => '2024-08-14'],
            ['first' => 'Joshua', 'last' => 'Ramos', 'gender' => 'Male', 'birth' => '2003-10-02', 'contact' => null, 'course' => 'BSBA', 'status' => 'dropped', 'level' => 2, 'admitted' => '2024-08-15'],
            ['first' => 'Isabel', 'last' => 'Castillo', 'gender' => 'Female', 'birth' => '2004-01-27', 'contact' => null, 'course' => 'BSIT', 'status' => 'leave_of_absence', 'level' => 2, 'admitted' => '2024-08-16'],
        ];
    }

    private function professors(): array
    {
        return [
            ['first' => 'Elena', 'last' => 'Villanueva', 'gender' => 'Female', 'birth' => '1986-05-18', 'username' => 'elena.villanueva', 'employee' => 'CDM-2026-771', 'department' => 'ICS', 'specialization' => 'Software Engineering'],
            ['first' => 'Marvin', 'last' => 'Rosario', 'gender' => 'Male', 'birth' => '1982-09-14', 'username' => 'marvin.rosario', 'employee' => 'CDM-2026-772', 'department' => 'IBE', 'specialization' => 'Business Management'],
        ];
    }
}
