<?php

namespace Database\Seeders;

use App\Models\Role;
use Carbon\CarbonImmutable;
use Faker\Factory as FakerFactory;
use Faker\Generator;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

class LargeDatasetSeeder extends Seeder
{
    public const DATASET_KEY = 'school-demo-v2';

    public const LEGACY_DATASET_KEY = 'school-demo-v1';

    public const GENERATED_USER_RECORD_TYPE = 'user';

    public const GENERATED_CABINET_RECORD_TYPE = 'cabinet';

    public const GENERATED_CAPACITY_RECORD_TYPE = 'appointment_capacity';

    public const PHYSICAL_RECORD_CABINET_CODES = ['B', 'C', 'D', 'E', 'F', 'G', 'H', 'I'];

    public const STUDENT_COUNT = 5_000;

    public const STUDENT_DOCUMENT_COUNT = 15_000;

    private const RESUBMISSION_REMARKS = [
        'The scan is blurry. Please upload a clearer copy.',
        'The page is cut off. Please upload the whole document.',
        'The name on the document does not match the student record.',
        'Please upload the copy with the school seal visible.',
    ];

    private int $generatedSubmissionCount = 0;

    public const DOCUMENT_REQUEST_COUNT = 25_000;

    public const APPOINTMENT_COUNT = 10_000;

    public const PENDING_REQUEST_COUNT = 10_000;

    public const APPROVED_REQUEST_COUNT = 400;

    public const COMPLETED_REQUEST_COUNT = 5_000;

    public const REJECTED_REQUEST_COUNT = 5_000;

    public const CANCELLED_REQUEST_COUNT = 4_600;

    public const PENDING_APPOINTMENT_COUNT = 600;

    public const CONFIRMED_APPOINTMENT_COUNT = 400;

    public const COMPLETED_APPOINTMENT_COUNT = 5_000;

    public const CANCELLED_APPOINTMENT_COUNT = 4_000;

    private const BATCH_SIZE = 500;

    private const STRESS_CABINET_COUNT = 8;

    private const STRESS_CABINET_ROWS = 10;

    private const STRESS_CABINET_COLUMNS = 10;

    private const STRESS_SLOT_CAPACITY = 20;

    private const STRESS_OCCUPANCY_SHUFFLE_SEED = 260_825;

    private const STRESS_STUDENT_SHUFFLE_SEED = 260_826;

    private const DOCUMENT_NAMES = [
        'Birth Certificate',
        'Form 137',
        'Good Moral Certificate',
        'Certificate of Enrollment',
        'Transcript of Records',
    ];

    private const PROFILE_PHOTO_PATHS = [
        './profile-images/prf1.jpg',
        './profile-images/prf2.jpg',
        './profile-images/prf3.jpg',
        './profile-images/prf4.jpg',
        './profile-images/prf5.jpg',
        './profile-images/prf6.jpg',
    ];

    private const MALE_FIRST_NAMES = [
        'Juan', 'Jose', 'Carlo', 'Mark', 'Paolo', 'Miguel', 'Angelo', 'Christian', 'Gabriel', 'Rafael',
        'Daniel', 'Joshua', 'Adrian', 'Vincent', 'Francis', 'Luis', 'Nathaniel', 'Emmanuel', 'Jericho', 'Ramon',
    ];

    private const FEMALE_FIRST_NAMES = [
        'Maria', 'Angela', 'Camille', 'Patricia', 'Anne', 'Sofia', 'Bianca', 'Jasmine', 'Alyssa', 'Nicole',
        'Gabriela', 'Andrea', 'Katrina', 'Mikaela', 'Isabel', 'Clarisse', 'Daniela', 'Regina', 'Liza', 'Maricel',
    ];

    private const FILIPINO_SURNAMES = [
        'Dela Cruz', 'Santos', 'Reyes', 'Garcia', 'Mendoza', 'Bautista', 'Ramos', 'Flores', 'Aquino', 'Castillo',
        'Navarro', 'Villanueva', 'Gonzales', 'Torres', 'Fernandez', 'Mercado', 'Castro', 'Rivera', 'Pascual',
        'Santiago', 'Valdez', 'Soriano', 'Agustin', 'Evangelista', 'Salazar', 'Manalo', 'Macapagal', 'Tolentino',
        'De Guzman', 'Lim', 'Tan',
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new LogicException('LargeDatasetSeeder is disabled in the production environment.');
        }
        self::assertSafeSeedTarget(
            DB::connection()->getDatabaseName(),
            DB::connection()->getConfig('host'),
            app()->environment('local'),
            getenv('VALIDATION_ALLOW_LOCAL_CDM_PORTAL_HOST') ?: null,
        );

        if (
            ! Schema::hasColumn('student_documents', 'availability_status')
            || ! Schema::hasColumns('document_requests', ['approved_at', 'completed_at', 'rejected_at', 'cancelled_at', 'verification_code_lookup', 'verification_code_hash', 'code_verified_at'])
            || ! Schema::hasColumn('appointments', 'active_slot_key')
            || ! Schema::hasColumns('cabinets', ['cabinet_code', 'rows', 'columns'])
            || ! Schema::hasColumns('cabinet_slots', ['cabinet_id', 'slot_code', 'capacity'])
            || ! Schema::hasColumns('student_record_locations', ['student_id', 'cabinet_slot_id', 'assigned_at'])
            || ! Schema::hasTable('generated_data_records')
            || ! Schema::hasTable('enrollment_applications')
            || ! Schema::hasTable('enrollment_subjects')
            || ! Schema::hasColumns('enrollment_subject_petitions', ['petition_type', 'failure_source_type', 'failure_source_id'])
            || ! Schema::hasTable('historical_grade_records')
            || ! Schema::hasTable('section_subject_meetings')
            || ! Schema::hasTable('grade_period_schedules')
        ) {
            throw new LogicException('Run php artisan migrate before LargeDatasetSeeder.');
        }

        $roleId = DB::table('roles')->where('role_name', Role::STUDENT)->value('id');
        $registrarIds = DB::table('registrar_staff')->pluck('id')->map(fn ($id) => (int) $id)->values();
        $studentDocumentTypes = DB::table('document_types')
            ->whereIn('document_name', self::DOCUMENT_NAMES)
            ->get(['id', 'document_name', 'processing_fee', 'requires_appointment'])
            ->keyBy('document_name');
        $activeDocumentTypes = DB::table('document_types')
            ->where('status', 'active')
            ->orderBy('id')
            ->get(['id', 'document_name', 'processing_fee', 'requires_appointment'])
            ->values();

        if (! $roleId) {
            throw new LogicException('The existing Student role is required. Run the normal seeders first.');
        }
        if ($registrarIds->isEmpty()) {
            throw new LogicException('At least one existing Registrar Staff record is required.');
        }
        if (! DB::table('registrar_staff')->join('users', 'users.id', '=', 'registrar_staff.user_id')
            ->where('users.status', 'active')->exists()) {
            throw new LogicException('An active Registrar Staff account is required for academic fixture review.');
        }
        if (! DB::table('courses')->join('curriculums', 'curriculums.course_id', '=', 'courses.id')
            ->where('courses.course_code', 'BSIT')->where('courses.status', 'active')
            ->where('curriculums.status', 'active')->exists()) {
            throw new LogicException('An active BSIT course with an active curriculum is required.');
        }
        if (! DB::table('academic_years')->where('status', 'active')->exists()
            || ! DB::table('semesters')->where('semester_name', 'First Semester')->where('status', 'active')->exists()) {
            throw new LogicException('An active academic year and active First Semester are required.');
        }

        if ($activeDocumentTypes->isEmpty()) {
            throw new LogicException('At least one active document type is required before generating the large dataset.');
        }

        $missingDocumentTypes = collect(self::DOCUMENT_NAMES)->diff($studentDocumentTypes->keys());
        if ($missingDocumentTypes->isNotEmpty()) {
            throw new LogicException('Missing existing document types: '.$missingDocumentTypes->join(', ').'. Run DocumentTypesSeeder first.');
        }
        $untrackedPrototypeCodes = DB::table('courses as course')
            ->leftJoin('generated_data_records as owned', function ($join): void {
                $join->on('owned.record_id', '=', 'course.id')
                    ->on('owned.record_created_at', '=', 'course.created_at')
                    ->where('owned.dataset_key', self::DATASET_KEY)
                    ->where('owned.record_type', 'courses');
            })
            ->whereIn('course.course_code', array_diff(ValidationProgramCatalog::codes(), ['BSIT']))
            ->whereNull('owned.record_id')
            ->pluck('course.course_code');
        if ($untrackedPrototypeCodes->isNotEmpty()) {
            throw new LogicException('Existing courses use prototype codes and will not be overwritten: '
                .$untrackedPrototypeCodes->join(', ').'.');
        }
        $untrackedCabinetCodes = DB::table('cabinets as cabinet')
            ->leftJoin('generated_data_records as owned', function ($join): void {
                $join->on('owned.record_id', '=', 'cabinet.id')
                    ->on('owned.record_created_at', '=', 'cabinet.created_at')
                    ->whereIn('owned.dataset_key', [self::DATASET_KEY, self::LEGACY_DATASET_KEY])
                    ->whereIn('owned.record_type', [self::GENERATED_CABINET_RECORD_TYPE, 'cabinets']);
            })
            ->whereIn('cabinet.cabinet_code', self::PHYSICAL_RECORD_CABINET_CODES)
            ->whereNull('owned.record_id')
            ->orderBy('cabinet.cabinet_code')
            ->pluck('cabinet.cabinet_code');
        if ($untrackedCabinetCodes->isNotEmpty()) {
            throw new LogicException('Existing untracked cabinet codes will not be overwritten: '
                .$untrackedCabinetCodes->join(', ').'.');
        }
        // Reject an invalid optional login password before any old fixture is removed.
        self::validationPassword();

        $startedAt = microtime(true);
        $this->command?->warn('Rebuilding only records identified by the internal generated-data registry. All changes roll back if the rebuild fails.');
        try {
            DB::transaction(fn () => $this->rebuildFixture((int) $roleId, $registrarIds, $studentDocumentTypes, $activeDocumentTypes));
        } catch (Throwable $exception) {
            $this->command?->warn('Validation rebuild rolled back. No cleanup or new fixture rows were committed.');
            throw $exception;
        }

        $this->command?->info(sprintf(
            'Large dataset ready in %.1f seconds: %s users/profiles/students, %s documents, %s requests, %s appointments.',
            microtime(true) - $startedAt,
            number_format(self::STUDENT_COUNT),
            number_format(self::STUDENT_DOCUMENT_COUNT),
            number_format(self::DOCUMENT_REQUEST_COUNT),
            number_format(self::APPOINTMENT_COUNT),
        ));
    }

    public static function assertSafeSeedTarget(
        ?string $databaseName,
        ?string $databaseHost,
        bool $isLocalEnvironment,
        ?string $confirmedLocalHost,
    ): void {
        $normalized = strtolower(trim((string) $databaseName));
        if ($normalized === '') {
            throw new LogicException('LargeDatasetSeeder requires a named database.');
        }
        if ($normalized === 'cdm_portal' && (
            ! $isLocalEnvironment
            || trim((string) $databaseHost) === ''
            || trim((string) $confirmedLocalHost) !== trim((string) $databaseHost)
        )) {
            throw new LogicException('LargeDatasetSeeder refuses cdm_portal unless APP_ENV=local and VALIDATION_ALLOW_LOCAL_CDM_PORTAL_HOST matches the configured DB_HOST. Never opt in on the deployed database.');
        }
    }

    private function rebuildFixture(int $roleId, Collection $registrarIds, Collection $studentDocumentTypes, Collection $activeDocumentTypes): void
    {
        $this->call(LargeDatasetCleanupSeeder::class);

        $remainingOwned = DB::table('generated_data_records')
            ->whereIn('dataset_key', [self::DATASET_KEY, self::LEGACY_DATASET_KEY])->count();
        if ($remainingOwned > 0) {
            throw new LogicException("Cannot rebuild validation data: {$remainingOwned} protected or stale fixture records remain after cleanup. Existing fixture data was preserved by rollback; use a fresh isolated database or review the external references.");
        }

        $conflictingCabinetCodes = DB::table('cabinets')
            ->whereIn('cabinet_code', self::PHYSICAL_RECORD_CABINET_CODES)
            ->orderBy('cabinet_code')
            ->pluck('cabinet_code');

        if ($conflictingCabinetCodes->isNotEmpty()) {
            throw new LogicException(
                'Cannot generate physical-record cabinets because these cabinet codes remain after cleanup: '
                .$conflictingCabinetCodes->join(', ').'.',
            );
        }

        $faker = FakerFactory::create('en_PH');
        $faker->seed(260824);
        $now = CarbonImmutable::now()->startOfSecond();
        $coursePairs = app(ValidationProgramCatalog::class)->seed($now);
        $programContexts = $coursePairs->flatMap(fn ($course) => collect(range(1, $course->years))
            ->map(fn (int $level) => (object) [
                'course_id' => $course->course_id, 'curriculum_id' => $course->curriculum_id,
                'year_level' => $level, 'program_years' => (int) $course->years,
            ]))->values();

        [$userIds, $studentIds] = $this->seedStudentAccounts($faker, $roleId, $programContexts, $now);
        $academicSummary = app(LargeAcademicSeeder::class)->seed($studentIds, $now);
        $this->command?->info($academicSummary);
        $this->seedPhysicalRecordLocations($studentIds, $now);
        $this->seedStudentDocuments($studentIds, $studentDocumentTypes, $now);
        $this->seedDocumentRequests(
            $studentIds,
            $activeDocumentTypes,
            $registrarIds,
            $now,
        );
        $this->seedAppointments($studentIds, $registrarIds, $now);
        $this->assertExpectedCounts($userIds, $studentIds);
    }

    /**
     * @return array{
     *     cabinet_count: int,
     *     cabinet_codes: array<int, string>,
     *     rows: int,
     *     columns: int,
     *     slots_per_cabinet: int,
     *     slot_count: int,
     *     slot_capacity: int,
     *     student_count: int,
     *     average_occupancy: float,
     *     minimum_occupancy: int,
     *     maximum_occupancy: int,
     *     slot_occupancies: array<int, int>
     * }
     */
    public static function physicalRecordStressPlan(): array
    {
        $perCabinetOccupancies = [
            ...array_fill(0, 20, 2),
            ...array_fill(0, 60, 7),
            ...array_fill(0, 15, 8),
            ...array_fill(0, 5, 9),
        ];
        $randomizer = new Randomizer(new Mt19937(self::STRESS_OCCUPANCY_SHUFFLE_SEED));
        $slotOccupancies = [];

        for ($cabinet = 0; $cabinet < self::STRESS_CABINET_COUNT; $cabinet++) {
            array_push($slotOccupancies, ...$randomizer->shuffleArray($perCabinetOccupancies));
        }

        $studentCount = array_sum($slotOccupancies);
        $slotCount = count($slotOccupancies);

        return [
            'cabinet_count' => self::STRESS_CABINET_COUNT,
            'cabinet_codes' => self::PHYSICAL_RECORD_CABINET_CODES,
            'rows' => self::STRESS_CABINET_ROWS,
            'columns' => self::STRESS_CABINET_COLUMNS,
            'slots_per_cabinet' => self::STRESS_CABINET_ROWS * self::STRESS_CABINET_COLUMNS,
            'slot_count' => $slotCount,
            'slot_capacity' => self::STRESS_SLOT_CAPACITY,
            'student_count' => $studentCount,
            'average_occupancy' => $studentCount / $slotCount,
            'minimum_occupancy' => min($slotOccupancies),
            'maximum_occupancy' => max($slotOccupancies),
            'slot_occupancies' => $slotOccupancies,
        ];
    }

    /**
     * @param  Collection<int, object{course_id: int, curriculum_id: int, year_level: int}>  $programContexts
     * @return array{0: Collection<int, int>, 1: Collection<int, int>}
     */
    private function seedStudentAccounts(Generator $faker, int $roleId, Collection $programContexts, CarbonImmutable $now): array
    {
        $password = self::validationPassword();
        $identities = $this->studentIdentities($faker, $programContexts);
        $users = [];

        foreach ($identities as $identity) {
            $users[] = [
                'username' => $identity['username'],
                'password' => $password,
                'role_id' => $roleId,
                // Only students who left the school lose portal access; graduates and students
                // on leave keep their accounts to request documents.
                'status' => in_array($identity['student_status'], ['transferred', 'dropped'], true) ? 'inactive' : 'active',
                'last_login' => null,
                'is_first_login' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        $this->insertBatches('users', $users);

        $userIdsByUsername = collect();
        foreach (array_chunk(array_column($identities, 'username'), self::BATCH_SIZE) as $usernameChunk) {
            $userIdsByUsername = $userIdsByUsername->merge(
                DB::table('users')->whereIn('username', $usernameChunk)->pluck('id', 'username')
            );
        }
        $userIds = collect($identities)
            ->map(fn (array $identity): int => (int) $userIdsByUsername[$identity['username']])
            ->values();
        $this->registerGeneratedRecords(self::GENERATED_USER_RECORD_TYPE, $userIds, $now);
        $profiles = [];

        foreach ($userIds as $offset => $userId) {
            $identity = $identities[$offset];
            $profiles[] = [
                'user_id' => $userId,
                'first_name' => $identity['first_name'],
                'middle_name' => $identity['middle_name'],
                'last_name' => $identity['last_name'],
                'suffix' => null,
                'gender' => $identity['gender'],
                'birth_date' => $identity['birth_date'],
                'civil_status' => 'Single',
                'email' => $identity['email'],
                'contact_number' => $identity['contact_number'],
                'address' => $identity['address'],
                'profile_photo' => $identity['profile_photo'],
                'nationality' => 'Filipino',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        $this->insertBatches('user_profiles', $profiles);
        $this->registerChildren('user_profiles', 'user_id', $userIds);

        $profileIdsByUser = collect();
        foreach ($userIds->chunk(self::BATCH_SIZE) as $userIdChunk) {
            $profileIdsByUser = $profileIdsByUser->union(
                DB::table('user_profiles')->whereIn('user_id', $userIdChunk->all())->pluck('id', 'user_id')
            );
        }
        $students = [];

        foreach ($userIds as $offset => $userId) {
            $identity = $identities[$offset];
            $students[] = [
                'user_id' => $userId,
                'user_profile_id' => $profileIdsByUser[$userId],
                'course_id' => $identity['course_id'],
                'curriculum_id' => $identity['curriculum_id'],
                'student_number' => $identity['student_number'],
                'admission_date' => '20'.$identity['batch'].'-08-01',
                'year_level' => $identity['year_level'],
                'student_status' => $identity['student_status'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        $this->insertBatches('students', $students);
        $this->registerChildren('students', 'user_id', $userIds);

        $studentIds = collect();
        foreach ($userIds->chunk(self::BATCH_SIZE) as $userIdChunk) {
            $studentIds = $studentIds->merge(
                DB::table('students')
                    ->whereIn('user_id', $userIdChunk->all())
                    ->orderBy('id')
                    ->pluck('id')
            );
        }
        $studentIds = $studentIds->map(fn ($id): int => (int) $id)->values();

        $this->command?->info('Generated '.number_format(self::STUDENT_COUNT).' users, profiles, and students.');

        return [$userIds, $studentIds];
    }

    /** @param Collection<int, int> $studentIds */
    private function seedPhysicalRecordLocations(Collection $studentIds, CarbonImmutable $now): void
    {
        $plan = self::physicalRecordStressPlan();
        $cabinetCodes = collect($plan['cabinet_codes']);
        $cabinetDescriptions = [
            'Student paper records storage',
            'Registrar physical records cabinet',
            'Archived student records',
        ];
        $cabinets = $cabinetCodes->map(fn (string $cabinetCode, int $offset): array => [
            'cabinet_code' => $cabinetCode,
            'description' => $cabinetDescriptions[$offset % count($cabinetDescriptions)],
            'rows' => self::STRESS_CABINET_ROWS,
            'columns' => self::STRESS_CABINET_COLUMNS,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        $this->insertBatches('cabinets', $cabinets);

        $cabinetIdsByCode = DB::table('cabinets')
            ->whereIn('cabinet_code', $cabinetCodes->all())
            ->pluck('id', 'cabinet_code');

        if ($cabinetIdsByCode->count() !== self::STRESS_CABINET_COUNT) {
            throw new LogicException('Unable to resolve all dedicated generated cabinets after insertion.');
        }
        $this->registerGeneratedRecords(
            self::GENERATED_CABINET_RECORD_TYPE,
            $cabinetIdsByCode->values()->map(fn ($id): int => (int) $id),
            $now,
        );

        $slots = [];
        $slotsPerCabinet = self::STRESS_CABINET_ROWS * self::STRESS_CABINET_COLUMNS;

        foreach ($cabinetCodes as $cabinetCode) {
            for ($position = 1; $position <= $slotsPerCabinet; $position++) {
                $slots[] = [
                    'cabinet_id' => $cabinetIdsByCode[$cabinetCode],
                    'slot_code' => $cabinetCode.$position,
                    'capacity' => self::STRESS_SLOT_CAPACITY,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        $this->insertBatches('cabinet_slots', $slots);
        $this->registerChildren('cabinet_slots', 'cabinet_id', $cabinetIdsByCode->values());

        $slotIds = DB::table('cabinet_slots')
            ->join('cabinets', 'cabinets.id', '=', 'cabinet_slots.cabinet_id')
            ->whereIn('cabinets.cabinet_code', $cabinetCodes->all())
            ->orderBy('cabinets.cabinet_code')
            ->orderBy('cabinet_slots.id')
            ->pluck('cabinet_slots.id')
            ->map(fn ($id): int => (int) $id)
            ->values();
        $expectedSlotCount = $plan['slot_count'];

        if ($slotIds->count() !== $expectedSlotCount) {
            throw new LogicException(sprintf(
                'Expected %d generated cabinet slots, but resolved %d.',
                $expectedSlotCount,
                $slotIds->count(),
            ));
        }

        if ($studentIds->count() !== $plan['student_count']) {
            throw new LogicException(sprintf(
                'Expected %d generated students for cabinet assignment, but received %d.',
                $plan['student_count'],
                $studentIds->count(),
            ));
        }

        $studentRandomizer = new Randomizer(new Mt19937(self::STRESS_STUDENT_SHUFFLE_SEED));
        $shuffledStudentIds = $studentRandomizer->shuffleArray($studentIds->all());
        $locations = [];
        $studentOffset = 0;

        foreach ($slotIds as $slotOffset => $slotId) {
            $occupancy = $plan['slot_occupancies'][$slotOffset];

            for ($position = 0; $position < $occupancy; $position++) {
                $locations[] = [
                    'student_id' => $shuffledStudentIds[$studentOffset++],
                    'cabinet_slot_id' => $slotId,
                    'assigned_at' => $now,
                    'remarks' => $position % 3 === 0
                        ? 'Filed with complete student records.'
                        : 'Assigned to registrar records storage.',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($studentOffset !== $studentIds->count()) {
            throw new LogicException('Cabinet occupancy plan did not consume every generated student exactly once.');
        }

        $this->insertBatches('student_record_locations', $locations);
        $this->registerChildren('student_record_locations', 'student_id', $studentIds);

        $actualOccupancies = DB::table('cabinet_slots')
            ->join('cabinets', 'cabinets.id', '=', 'cabinet_slots.cabinet_id')
            ->leftJoin('student_record_locations', 'student_record_locations.cabinet_slot_id', '=', 'cabinet_slots.id')
            ->whereIn('cabinets.cabinet_code', $cabinetCodes->all())
            ->selectRaw('COUNT(student_record_locations.id) as occupancy')
            ->groupBy('cabinet_slots.id')
            ->get()
            ->pluck('occupancy')
            ->map(fn ($occupancy): int => (int) $occupancy)
            ->values();
        $actualStudentCount = $actualOccupancies->sum();
        $actualAverage = (float) $actualOccupancies->average();
        $actualMinimum = (int) $actualOccupancies->min();
        $actualMaximum = (int) $actualOccupancies->max();
        $expectedDistribution = collect($plan['slot_occupancies'])->countBy()->sortKeys()->all();
        $actualDistribution = $actualOccupancies->countBy()->sortKeys()->all();

        if (
            $actualOccupancies->count() !== $plan['slot_count']
            || $actualStudentCount !== $plan['student_count']
            || $actualMinimum !== $plan['minimum_occupancy']
            || $actualMaximum !== $plan['maximum_occupancy']
            || $actualMaximum > $plan['slot_capacity']
            || $actualDistribution !== $expectedDistribution
        ) {
            throw new LogicException(sprintf(
                'Generated cabinet verification failed: %d slots, %d students, %.2f average, %d minimum, %d maximum.',
                $actualOccupancies->count(),
                $actualStudentCount,
                $actualAverage,
                $actualMinimum,
                $actualMaximum,
            ));
        }

        $this->command?->info(sprintf(
            'Generated %s cabinets, %s slots, and %s student record locations (%.2f average, %d minimum, %d maximum per slot).',
            number_format(self::STRESS_CABINET_COUNT),
            number_format($expectedSlotCount),
            number_format($studentIds->count()),
            $actualAverage,
            $actualMinimum,
            $actualMaximum,
        ));
    }

    /**
     * @param  Collection<int, int>  $studentIds
     * @param  Collection<string, object>  $documentTypes
     */
    private function seedStudentDocuments(Collection $studentIds, Collection $documentTypes, CarbonImmutable $now): void
    {
        $types = collect(self::DOCUMENT_NAMES)->map(fn (string $name) => $documentTypes[$name])->values();
        $studentUsers = collect();
        foreach ($studentIds->chunk(self::BATCH_SIZE) as $chunk) {
            $studentUsers = $studentUsers->union(DB::table('students')->whereIn('id', $chunk->all())->pluck('user_id', 'id'));
        }
        $reviewer = DB::table('registrar_staff')->join('users', 'users.id', '=', 'registrar_staff.user_id')
            ->where('users.status', 'active')->orderBy('users.id')->value('users.id');
        $rows = [];
        $uploads = [];

        foreach ($studentIds as $offset => $studentId) {
            $documentCount = 3;

            for ($documentOffset = 0; $documentOffset < $documentCount; $documentOffset++) {
                $documentType = $types[($offset + $documentOffset) % $types->count()];
                $available = $offset < 250 || (($offset + $documentOffset) % 4 !== 0);
                $row = [
                    'student_id' => $studentId,
                    'document_type_id' => $documentType->id,
                    'document_storage_location_id' => null,
                    'file_path' => null,
                    'verification_status' => $available ? 'verified' : 'pending',
                    'verification_version' => 1,
                    'availability_status' => $available ? 'available' : 'missing',
                    'remarks' => $available ? 'Verified student record.' : 'Awaiting supporting document.',
                    'submitted_date' => $available ? $now->subDays(($offset * 7 + $documentOffset) % 1_000)->toDateString() : null,
                    'verified_at' => null,
                    'verified_by_user_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $versions = $this->uploadedVersions($offset * $documentCount + $documentOffset, $documentType, (int) $studentId, $studentUsers[$studentId] ?? null, $reviewer, $now);
                if ($versions !== []) {
                    $latest = end($versions);
                    $row = [...$row,
                        'file_path' => $latest['file_path'],
                        'verification_version' => $latest['version'],
                        'verification_status' => $latest['verification_status'],
                        'availability_status' => $latest['verification_status'] === 'verified' ? 'available' : $row['availability_status'],
                        'remarks' => match ($latest['verification_status']) {
                            'verified' => 'Verified student record.',
                            'rejected' => 'A clearer copy was requested.',
                            default => 'Uploaded copy waiting for review.',
                        },
                        'submitted_date' => CarbonImmutable::parse($latest['submitted_at'])->toDateString(),
                        'verified_at' => $latest['verification_status'] === 'verified' ? $latest['reviewed_at'] : null,
                        'verified_by_user_id' => $latest['verification_status'] === 'verified' ? $latest['reviewed_by_user_id'] : null,
                    ];
                    $uploads[$studentId.':'.$documentType->id] = $versions;
                }
                $rows[] = $row;

                if (count($rows) >= self::BATCH_SIZE) {
                    DB::table('student_documents')->insert($rows);
                    $rows = [];
                }
            }
        }
        if ($rows !== []) {
            DB::table('student_documents')->insert($rows);
        }

        $this->registerChildren('student_documents', 'student_id', $studentIds);
        $this->command?->info('Generated '.number_format(self::STUDENT_DOCUMENT_COUNT).' student document records.');
        $this->seedDocumentSubmissions($studentIds, $uploads, $now);
    }

    /**
     * Uploaded versions for Student Records' Document Submissions: about a third of the documents
     * (never Birth Certificates, which that list leaves out) were uploaded by the student, the
     * Registrar, or imported, over the last 60 days. Most are verified, some wait for review,
     * some were sent back, and some were sent back and uploaded again as version 2.
     *
     * @return list<array<string, mixed>>
     */
    private function uploadedVersions(int $key, object $documentType, int $studentId, ?int $studentUserId, ?int $reviewer, CarbonImmutable $now): array
    {
        if ($documentType->document_name === 'Birth Certificate' || $key % 2 !== 0 || ! $reviewer) {
            return [];
        }
        $n = intdiv($key, 2);
        $source = match (true) {
            $n % 10 < 7 => $studentUserId,
            $n % 10 < 9 => $reviewer,
            default => null,
        };
        $scenario = $source === null ? 19 : $n % 20;
        $path = fn (int $version): string => sprintf('student-documents/%d/%d-%s/%s.%s', $studentId, $documentType->id,
            Str::slug($documentType->document_name), Str::uuid(), $n % 4 === 0 ? 'jpg' : 'pdf');
        $at = fn (int $daysAgo): CarbonImmutable => $now->subDays($daysAgo)->subHours($n % 9)->subMinutes(($n * 13) % 60)->startOfMinute();
        $remark = self::RESUBMISSION_REMARKS[$n % count(self::RESUBMISSION_REMARKS)];
        $version = fn (int $number, CarbonImmutable $submitted, string $status, ?CarbonImmutable $reviewed, ?string $note = null): array => [
            'version' => $number, 'file_path' => $path($number), 'submitted_by_user_id' => $source,
            'submitted_at' => $submitted, 'verification_status' => $status,
            'reviewed_by_user_id' => $reviewed ? $reviewer : null, 'reviewed_at' => $reviewed, 'review_remark' => $note,
        ];

        if ($scenario <= 2) {
            $first = $at(6 + ($n * 7) % 50);
            $second = $first->addDays(3);

            return [
                $version(1, $first, 'rejected', $first->addDay(), $remark),
                $scenario === 0 ? $version(2, $second, 'pending', null) : $version(2, $second, 'verified', $second->addDay()),
            ];
        }
        if ($scenario <= 7) {
            return [$version(1, $at($n % 14), 'pending', null)];
        }
        if ($scenario === 8) {
            $submitted = $at(3 + $n % 30);

            return [$version(1, $submitted, 'rejected', $submitted->addDay(), $remark)];
        }
        $submitted = $at(4 + ($n * 7) % 56);

        return [$version(1, $submitted, 'verified', $source === null ? $submitted : $submitted->addDays(1 + $n % 3))];
    }

    /** @param array<string, list<array<string, mixed>>> $uploads keyed by "student_id:document_type_id" */
    private function seedDocumentSubmissions(Collection $studentIds, array $uploads, CarbonImmutable $now): void
    {
        $rows = [];
        $documentIds = collect();
        foreach ($studentIds->chunk(self::BATCH_SIZE) as $chunk) {
            foreach (DB::table('student_documents')->whereIn('student_id', $chunk->all())->get(['id', 'student_id', 'document_type_id']) as $document) {
                foreach ($uploads[$document->student_id.':'.$document->document_type_id] ?? [] as $upload) {
                    $rows[] = [...$upload, 'student_document_id' => $document->id, 'created_at' => $now, 'updated_at' => $now];
                    $documentIds->push($document->id);
                }
                if (count($rows) >= self::BATCH_SIZE) {
                    $this->insertBatches('student_document_submissions', $rows);
                    $rows = [];
                }
            }
        }
        if ($rows !== []) {
            $this->insertBatches('student_document_submissions', $rows);
        }
        $this->registerChildren('student_document_submissions', 'student_document_id', $documentIds->unique()->values());
        $this->generatedSubmissionCount = count(array_merge(...array_values($uploads ?: [[]])));
        $this->command?->info('Generated '.number_format($this->generatedSubmissionCount).' uploaded document versions for Document Submissions.');
    }

    /**
     * @param  Collection<int, int>  $studentIds
     * @param  Collection<int, object>  $activeDocumentTypes
     * @param  Collection<int, int>  $registrarIds
     */
    private function seedDocumentRequests(
        Collection $studentIds,
        Collection $activeDocumentTypes,
        Collection $registrarIds,
        CarbonImmutable $now,
    ): void {
        $purposes = [
            'Scholarship requirement',
            'Employment requirement',
            'Transfer requirement',
            'Personal records',
            'Board examination requirement',
            'Government requirement',
            'School requirement',
        ];
        $rows = [];

        foreach ($studentIds as $studentOffset => $studentId) {
            foreach (range(0, 4) as $requestOffset) {
                $sequence = ($studentOffset * 5) + $requestOffset;
                $status = $this->requestStatus($sequence);
                $documentType = $activeDocumentTypes[$sequence % $activeDocumentTypes->count()];
                $quantity = 1 + ($sequence % 3);
                $ageDays = $status === 'pending' ? $sequence % 30 : 14 + (($sequence * 17) % 720);
                $requestAt = $now->subDays($ageDays)->startOfDay()->addHours(9);
                $approvedAt = in_array($status, ['approved', 'completed'], true) ? $requestAt->addDay() : null;
                $completedAt = $status === 'completed' ? $requestAt->addDays(4) : null;
                $rejectedAt = $status === 'rejected' ? $requestAt->addDay() : null;
                $cancelledAt = $status === 'cancelled' ? $requestAt->addDays(2) : null;
                $handled = $status !== 'pending';
                $claimCode = $status === 'approved' ? sprintf('%06d', 100000 + ($sequence % 800000)) : null;

                $rows[] = [
                    'student_id' => $studentId,
                    'document_type_id' => $documentType->id,
                    'registrar_staff_id' => $handled ? $registrarIds[$sequence % $registrarIds->count()] : null,
                    'quantity' => $quantity,
                    'total_fee' => (float) $documentType->processing_fee * $quantity,
                    'purpose' => $purposes[$sequence % count($purposes)],
                    'status' => $status,
                    'request_date' => $requestAt->toDateString(),
                    'release_date' => $completedAt?->toDateString(),
                    'remarks' => match ($status) {
                        'pending' => 'Awaiting registrar review.',
                        'rejected' => 'Awaiting supporting document.',
                        'cancelled' => $sequence % 3 === 0 ? 'Cancelled after a missed collection date.' : 'Request cancelled by registrar.',
                        default => null,
                    },
                    'approved_at' => $approvedAt,
                    'completed_at' => $completedAt,
                    'rejected_at' => $rejectedAt,
                    'cancelled_at' => $cancelledAt,
                    'verification_code_lookup' => $claimCode ? hash_hmac('sha256', $claimCode, (string) config('app.key')) : null,
                    'verification_code_hash' => $claimCode ? Hash::make($claimCode) : null,
                    'code_verified_at' => $status === 'completed' ? $requestAt->addDays(3) : null,
                    'created_at' => $requestAt,
                    'updated_at' => $completedAt ?? $cancelledAt ?? $rejectedAt ?? $approvedAt ?? $requestAt,
                ];

                if (count($rows) >= self::BATCH_SIZE) {
                    DB::table('document_requests')->insert($rows);
                    $rows = [];
                }
            }
        }
        if ($rows !== []) {
            DB::table('document_requests')->insert($rows);
        }

        $this->registerChildren('document_requests', 'student_id', $studentIds);
        $this->command?->info('Generated '.number_format(self::DOCUMENT_REQUEST_COUNT).' document requests with current workflow statuses.');
    }

    /**
     * @param  Collection<int, int>  $studentIds
     * @param  Collection<int, int>  $registrarIds
     */
    private function seedAppointments(Collection $studentIds, Collection $registrarIds, CarbonImmutable $now): void
    {
        $requestIds = collect();
        foreach ($studentIds->chunk(self::BATCH_SIZE) as $chunk) {
            $requestIds = $requestIds->merge(DB::table('document_requests')->whereIn('student_id', $chunk->all())->orderBy('id')->pluck('id'));
        }
        $requests = collect();
        foreach ($requestIds->chunk(self::BATCH_SIZE) as $chunk) {
            $requests = $requests->merge(DB::table('document_requests')->whereIn('id', $chunk->all())->orderBy('id')->get(['id', 'student_id', 'status', 'request_date']));
        }
        $activeDates = $this->validActiveDates(self::PENDING_APPOINTMENT_COUNT + self::CONFIRMED_APPOINTMENT_COUNT, $now);
        $confirmedDates = array_slice($activeDates, 0, self::CONFIRMED_APPOINTMENT_COUNT);
        $pendingDates = array_slice($activeDates, self::CONFIRMED_APPOINTMENT_COUNT);
        $confirmedOffset = 0;
        $pendingOffset = 0;
        $rows = [];
        foreach ($requests as $offset => $request) {
            $status = $this->appointmentStatus($request->status, $offset);
            if (! $status) {
                continue;
            }
            $active = in_array($status, ['pending', 'confirmed'], true);
            $appointmentDate = $active
                ? ($status === 'confirmed' ? $confirmedDates[$confirmedOffset++] : $pendingDates[$pendingOffset++])
                : CarbonImmutable::parse($request->request_date)->addDays(2 + ($offset % 12));
            $createdAt = CarbonImmutable::parse($request->request_date)->startOfDay();
            $rows[] = [
                'student_id' => $request->student_id,
                'document_request_id' => $request->id,
                'registrar_staff_id' => $registrarIds[$offset % $registrarIds->count()],
                'appointment_date' => $appointmentDate->toDateString(),
                'appointment_time' => '00:00:00',
                'active_slot_key' => null,
                'purpose' => 'Document request collection.',
                'status' => $status,
                'remarks' => match ($status) {
                    'completed' => 'Document collected by student.',
                    'cancelled' => 'Appointment cancelled.',
                    default => null,
                },
                'created_at' => $createdAt,
                'completed_at' => $status === 'completed' ? $appointmentDate->startOfDay()->addHours(2) : null,
                'cancelled_at' => $status === 'cancelled' ? $appointmentDate->startOfDay()->addHours(1) : null,
                'updated_at' => $active ? $now : $appointmentDate->startOfDay()->addHours(2),
            ];

            if (count($rows) >= self::BATCH_SIZE) {
                DB::table('appointments')->insert($rows);
                $rows = [];
            }
        }
        if ($rows !== []) {
            DB::table('appointments')->insert($rows);
        }

        $this->seedStatusChanges($requestIds, $registrarIds, $now);
        $this->registerChildren('appointments', 'student_id', $studentIds);
        $this->registerChildren('document_request_status_changes', 'document_request_id', $requestIds);
        $this->command?->info('Generated '.number_format(self::APPOINTMENT_COUNT).' date-only appointments. Active queue date: '.$activeDates[0]->toDateString().'.');
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function insertBatches(string $table, array $rows): void
    {
        foreach (array_chunk($rows, self::BATCH_SIZE) as $batch) {
            DB::table($table)->insert($batch);
        }
    }

    /**
     * @param  Collection<int, int>  $userIds
     * @param  Collection<int, int>  $studentIds
     */
    private function assertExpectedCounts(Collection $userIds, Collection $studentIds): void
    {
        $counts = [
            'users' => $userIds->count(),
            'profiles' => $this->countForUsers('user_profiles', $userIds),
            'students' => $studentIds->count(),
            'documents' => $this->countForStudents('student_documents', $studentIds),
            'requests' => $this->countForStudents('document_requests', $studentIds),
            'appointments' => $this->countForStudents('appointments', $studentIds),
            'record_locations' => $this->countForStudents('student_record_locations', $studentIds),
            'submissions' => $this->countSubmissionsForStudents($studentIds),
        ];
        $expected = [
            'users' => self::STUDENT_COUNT,
            'profiles' => self::STUDENT_COUNT,
            'students' => self::STUDENT_COUNT,
            'documents' => self::STUDENT_DOCUMENT_COUNT,
            'requests' => self::DOCUMENT_REQUEST_COUNT,
            'appointments' => self::APPOINTMENT_COUNT,
            'record_locations' => self::STUDENT_COUNT,
            'submissions' => $this->generatedSubmissionCount,
        ];

        if ($counts !== $expected) {
            throw new LogicException('Large dataset count verification failed: '.json_encode($counts, JSON_THROW_ON_ERROR));
        }
    }

    /** @param Collection<int, int> $studentIds */
    private function countSubmissionsForStudents(Collection $studentIds): int
    {
        $count = 0;
        foreach ($studentIds->chunk(self::BATCH_SIZE) as $chunk) {
            $count += DB::table('student_document_submissions')
                ->join('student_documents', 'student_documents.id', '=', 'student_document_submissions.student_document_id')
                ->whereIn('student_documents.student_id', $chunk->all())->count();
        }

        return $count;
    }

    /** @param Collection<int, int> $studentIds */
    private function countForStudents(string $table, Collection $studentIds): int
    {
        $count = 0;

        foreach ($studentIds->chunk(self::BATCH_SIZE) as $studentIdChunk) {
            $count += DB::table($table)->whereIn('student_id', $studentIdChunk->all())->count();
        }

        return $count;
    }

    /** @param Collection<int, int> $userIds */
    private function countForUsers(string $table, Collection $userIds): int
    {
        $count = 0;

        foreach ($userIds->chunk(self::BATCH_SIZE) as $userIdChunk) {
            $count += DB::table($table)->whereIn('user_id', $userIdChunk->all())->count();
        }

        return $count;
    }

    /** @param Collection<int, int> $recordIds */
    private function registerChildren(string $table, string $parentColumn, Collection $parentIds): void
    {
        // Called inside the creation transaction for these newly generated parents.
        foreach ($parentIds->chunk(self::BATCH_SIZE) as $ids) {
            $rows = DB::table($table)->whereIn($parentColumn, $ids)->get(['id', 'created_at']);
            $ledger = $rows->map(fn ($row) => ['dataset_key' => self::DATASET_KEY,
                'record_type' => $table, 'record_id' => $row->id,
                'record_created_at' => $row->created_at, 'created_at' => now(), 'updated_at' => now()])->all();
            $this->insertBatches('generated_data_records', $ledger);
        }
    }

    private function registerGeneratedRecords(string $recordType, Collection $recordIds, CarbonImmutable $createdAt): void
    {
        $registeredAt = CarbonImmutable::now()->startOfSecond();
        $rows = $recordIds->map(fn (int $recordId): array => [
            'dataset_key' => self::DATASET_KEY,
            'record_type' => $recordType,
            'record_id' => $recordId,
            'record_created_at' => $createdAt,
            'created_at' => $registeredAt,
            'updated_at' => $registeredAt,
        ])->all();

        $this->insertBatches('generated_data_records', $rows);
    }

    private function studentStatus(int $sequence): string
    {
        return match (true) {
            $sequence % 100 < 72 => 'regular',
            $sequence % 100 < 90 => 'irregular',
            $sequence % 100 < 94 => 'leave_of_absence',
            $sequence % 100 < 97 => 'graduated',
            $sequence % 100 < 99 => 'transferred',
            default => 'dropped',
        };
    }

    /** Every generated Student and Professor account signs in with this password (local/test data only). */
    public const DEFAULT_ACCOUNT_PASSWORD = 'pass1234';

    /**
     * The hashed password for every generated account: VALIDATION_DATA_PASSWORD when set, otherwise
     * DEFAULT_ACCOUNT_PASSWORD. The seeder refuses production, so these known passwords stay in test data.
     */
    public static function validationPassword(): string
    {
        $plain = env('VALIDATION_DATA_PASSWORD');
        if ($plain === null || $plain === '') {
            $plain = self::DEFAULT_ACCOUNT_PASSWORD;
        }
        if (! is_string($plain) || strlen($plain) < 8) {
            throw new LogicException('VALIDATION_DATA_PASSWORD must contain at least 8 characters.');
        }

        return Hash::make($plain);
    }

    /**
     * With VALIDATION_DATA_EMAIL set (e.g. tester@gmail.com), every generated account gets its own
     * plus-address of that inbox (tester+s26-00001@gmail.com), so all their mail reaches one tester
     * while each address stays unique. Unset, generated accounts keep undeliverable example.test addresses.
     */
    public static function validationEmail(string $tag): ?string
    {
        $inbox = env('VALIDATION_DATA_EMAIL');
        if ($inbox === null || $inbox === '') {
            return null;
        }
        $inbox = strtolower(trim((string) $inbox));
        if (! filter_var($inbox, FILTER_VALIDATE_EMAIL) || str_contains($inbox, '+')) {
            throw new LogicException('VALIDATION_DATA_EMAIL must be a plain email address without a "+" tag.');
        }
        [$local, $domain] = explode('@', $inbox, 2);
        $tag = trim((string) preg_replace('/[^a-z0-9-]+/', '-', strtolower($tag)), '-');

        return "{$local}+{$tag}@{$domain}";
    }

    private function requestStatus(int $sequence): string
    {
        return match (true) {
            $sequence < self::PENDING_REQUEST_COUNT => 'pending',
            $sequence < self::PENDING_REQUEST_COUNT + self::APPROVED_REQUEST_COUNT => 'approved',
            $sequence < self::PENDING_REQUEST_COUNT + self::APPROVED_REQUEST_COUNT + self::COMPLETED_REQUEST_COUNT => 'completed',
            $sequence < self::PENDING_REQUEST_COUNT + self::APPROVED_REQUEST_COUNT + self::COMPLETED_REQUEST_COUNT + self::REJECTED_REQUEST_COUNT => 'rejected',
            default => 'cancelled',
        };
    }

    private function appointmentStatus(string $requestStatus, int $sequence): ?string
    {
        return match ($requestStatus) {
            'pending' => $sequence < self::PENDING_APPOINTMENT_COUNT ? 'pending' : null,
            'approved' => 'confirmed',
            'completed' => 'completed',
            'cancelled' => $sequence < self::PENDING_REQUEST_COUNT + self::APPROVED_REQUEST_COUNT + self::COMPLETED_REQUEST_COUNT + self::REJECTED_REQUEST_COUNT + self::CANCELLED_APPOINTMENT_COUNT ? 'cancelled' : null,
            default => null,
        };
    }

    /** @return array<int, CarbonImmutable> */
    private function validActiveDates(int $count, CarbonImmutable $now): array
    {
        $settings = DB::table('appointment_availability_settings')->first();
        $blocked = DB::table('appointment_blocked_dates')->where('is_active', true)->pluck('blocked_date')->flip()->all();
        $dates = [];
        $date = $now->setTimezone('Asia/Manila')->startOfDay();
        while (count($dates) < $count) {
            $weekend = ($date->isSaturday() && ($settings->block_saturday ?? true)) || ($date->isSunday() && ($settings->block_sunday ?? true));
            if (! $weekend && ! isset($blocked[$date->toDateString()])) {
                for ($slot = 0; $slot < 5 && count($dates) < $count; $slot++) {
                    $dates[] = $date;
                }
            }
            $date = $date->addDay();
        }

        return $dates;
    }

    /** @param Collection<int, int> $requestIds @param Collection<int, int> $registrarIds */
    private function seedStatusChanges(Collection $requestIds, Collection $registrarIds, CarbonImmutable $now): void
    {
        $requests = collect();
        foreach ($requestIds->chunk(self::BATCH_SIZE) as $chunk) {
            $requests = $requests->merge(DB::table('document_requests')->whereIn('id', $chunk->all())->orderBy('id')->get(['id', 'status', 'created_at', 'approved_at', 'completed_at', 'rejected_at', 'cancelled_at']));
        }
        $rows = [];
        foreach ($requests as $offset => $request) {
            $staff = $registrarIds[$offset % $registrarIds->count()];
            $add = function (string $from, string $to, string $action, $at, string $actor = 'registrar') use (&$rows, $request, $staff): void {
                $rows[] = ['document_request_id' => $request->id, 'registrar_staff_id' => $actor === 'system' ? null : $staff, 'actor_type' => $actor, 'from_status' => $from, 'to_status' => $to, 'action' => $action, 'reason' => null, 'created_at' => $at, 'updated_at' => $at];
            };
            if ($request->status === 'approved') {
                $add('pending', 'approved', 'approved', $request->approved_at);
            }
            if ($request->status === 'completed') {
                $add('pending', 'approved', 'approved', $request->approved_at);
                $add('approved', 'completed', 'completed', $request->completed_at);
            }
            if ($request->status === 'rejected') {
                $add('pending', 'rejected', 'rejected', $request->rejected_at);
            }
            if ($request->status === 'cancelled') {
                $add('pending', 'cancelled', 'cancelled', $request->cancelled_at, $offset % 3 === 0 ? 'system' : 'registrar');
            }
            if (count($rows) >= self::BATCH_SIZE) {
                DB::table('document_request_status_changes')->insert($rows);
                $rows = [];
            }
        }
        if ($rows !== []) {
            DB::table('document_request_status_changes')->insert($rows);
        }
    }

    /**
     * @return array<int, array{
     *     sequence: int,
     *     batch: string,
     *     year_level: int,
     *     student_number: string,
     *     username: string,
     *     email: string,
     *     first_name: string,
     *     middle_name: string|null,
     *     last_name: string,
     *     gender: string,
     *     birth_date: string,
     *     contact_number: string,
     *     address: string,
     *     profile_photo: string
     * }>
     */
    private function studentIdentities(Generator $faker, Collection $programContexts): array
    {
        $batchSequences = ['22' => 0, '23' => 0, '24' => 0, '25' => 0, '26' => 0];
        $batchForYearLevel = [1 => '26', 2 => '25', 3 => '24', 4 => '23'];
        $usedStudentNumbers = array_fill_keys(DB::table('students')->whereNotNull('student_number')->pluck('student_number')->all(), true);
        $usedUsernames = array_fill_keys(
            DB::table('users')->pluck('username')->map(fn (string $username): string => strtolower($username))->all(),
            true,
        );
        $usedEmails = array_fill_keys(
            DB::table('user_profiles')->whereNotNull('email')->pluck('email')->map(fn (string $email): string => strtolower($email))->all(),
            true,
        );
        $streets = ['Mabini Street', 'Rizal Street', 'Bonifacio Street', 'J. P. Laurel Street', 'Sampaguita Street'];
        $barangays = ['San Jose', 'San Rafael', 'Manggahan', 'Burgos', 'Balite'];
        $municipalities = ['Rodriguez, Rizal', 'San Mateo, Rizal', 'Marikina City', 'Quezon City'];
        $identities = [];

        for ($sequence = 1; $sequence <= self::STUDENT_COUNT; $sequence++) {
            $context = $programContexts[($sequence - 1) % $programContexts->count()];
            // Batch 2022 students are delayed: still enrolled as irregular students in their
            // program's final year instead of having graduated on schedule.
            $delayed = $sequence % 20 === 0;
            $yearLevel = $delayed ? $context->program_years : $context->year_level;
            $batch = $delayed ? '22' : $batchForYearLevel[$yearLevel];
            $gender = $sequence % 2 === 0 ? 'Female' : 'Male';
            $firstNames = $gender === 'Male' ? self::MALE_FIRST_NAMES : self::FEMALE_FIRST_NAMES;
            $firstName = $firstNames[($sequence * 7) % count($firstNames)];
            $lastName = self::FILIPINO_SURNAMES[(($sequence * 11) + intdiv($sequence, count($firstNames))) % count(self::FILIPINO_SURNAMES)];
            $middleName = $sequence % 4 === 0
                ? null
                : self::FILIPINO_SURNAMES[(($sequence * 13) + 5) % count(self::FILIPINO_SURNAMES)];
            $identityBase = Str::of($firstName.'.'.$lastName)
                ->ascii()
                ->lower()
                ->replaceMatches('/[^a-z0-9]+/', '.')
                ->trim('.')
                ->value() ?: 'student';
            $usernameBase = rtrim(substr($identityBase, 0, 44), '.');

            do {
                $batchSequence = ++$batchSequences[$batch];
                $studentNumber = $batch.'-'.sprintf('%05d', $batchSequence);
            } while (isset($usedStudentNumbers[$studentNumber]));

            $usernameSequence = $batchSequence;
            do {
                $username = $usernameBase.str_pad((string) $usernameSequence, 2, '0', STR_PAD_LEFT);
                $usernameSequence++;
            } while (isset($usedUsernames[$username]));

            $email = self::validationEmail('s'.$studentNumber);
            if ($email !== null && isset($usedEmails[$email])) {
                throw new LogicException("Generated email {$email} already belongs to another account; no existing record will be overwritten.");
            }
            $emailSequence = 1;
            while ($email === null || isset($usedEmails[$email])) {
                $email = $identityBase.($emailSequence === 1 ? '' : $emailSequence).'@example.test';
                $emailSequence++;
            }

            $usedStudentNumbers[$studentNumber] = true;
            $usedUsernames[$username] = true;
            $usedEmails[$email] = true;

            $identities[] = [
                'sequence' => $sequence,
                'batch' => $batch,
                'year_level' => $yearLevel,
                'student_status' => $delayed ? 'irregular' : $this->studentStatus($sequence),
                'course_id' => $context->course_id,
                'curriculum_id' => $context->curriculum_id,
                'student_number' => $studentNumber,
                'username' => $username,
                'email' => $email,
                'first_name' => $firstName,
                'middle_name' => $middleName,
                'last_name' => $lastName,
                'gender' => $gender,
                'birth_date' => $faker->dateTimeBetween('-24 years', '-17 years')->format('Y-m-d'),
                'contact_number' => '0917'.str_pad((string) (1_000_000 + $sequence), 7, '0', STR_PAD_LEFT),
                'address' => sprintf(
                    '%d %s, Barangay %s, %s',
                    1 + ($sequence % 240),
                    $streets[$sequence % count($streets)],
                    $barangays[$sequence % count($barangays)],
                    $municipalities[$sequence % count($municipalities)],
                ),
                'profile_photo' => $faker->randomElement(self::PROFILE_PHOTO_PATHS),
            ];
        }

        return $identities;
    }
}
