<?php

namespace App\Services;

use App\Mail\StudentAccountVisitMail;
use App\Models\Student;
use App\Models\StudentAccountVisitRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Account recovery visits: a Student who cannot reach the enrollment email asks to see the
 * Registrar, who checks the physical school ID and corrects the email in the same step.
 *
 * Every change is e-mailed to the contact address, because the requester cannot sign in. Dates
 * are school dates (Asia/Manila), not server (UTC) dates.
 */
class StudentAccountVisitService
{
    public const TIMEZONE = 'Asia/Manila';

    public const OPEN = ['requested', 'scheduled'];

    /** Days after the preferred or scheduled date before an unhandled request closes itself. */
    private const EXPIRE_AFTER_DAYS = 7;

    public function __construct(private readonly StudentAccountActivationService $activation) {}

    public static function today(): string
    {
        return CarbonImmutable::now(self::TIMEZONE)->toDateString();
    }

    /** The short code shown on the visit pass and typed into the Registrar's search. */
    public static function shortCode(string $reference): string
    {
        $hex = strtoupper(str_replace('-', '', $reference));

        return substr($hex, 0, 4).'-'.substr($hex, 4, 4);
    }

    /**
     * A repeated request (same Student number and contact email, still open) returns the open one
     * and e-mails its reference again, so a lost reference is recovered instead of duplicated.
     *
     * @param  array<string, string>  $data
     * @return array{0: StudentAccountVisitRequest, 1: bool}
     */
    public function request(array $data): array
    {
        $this->expireStale();
        $number = trim($data['student_number']);
        $email = mb_strtolower(trim($data['contact_email']));

        [$visit, $repeated] = DB::transaction(function () use ($data, $number, $email): array {
            $open = StudentAccountVisitRequest::query()->where('student_number', $number)
                ->where('contact_email', $email)->whereIn('status', self::OPEN)->lockForUpdate()->latest('id')->first();
            if ($open !== null) {
                return [$open, true];
            }

            return [StudentAccountVisitRequest::query()->create([
                'reference' => (string) Str::uuid(),
                'status' => 'requested',
                'student_number' => $number,
                'student_id' => Student::query()->where('student_number', $number)->value('id'),
                'full_name' => trim($data['full_name']),
                'contact_email' => $email,
                'preferred_date' => $data['preferred_date'],
                'preferred_time' => $data['preferred_time'],
            ]), false];
        });

        $this->notify($visit, 'requested');

        return [$visit, $repeated];
    }

    public function schedule(User $registrar, StudentAccountVisitRequest $visit, string $date, string $time): StudentAccountVisitRequest
    {
        if ($date < self::today()) {
            throw ValidationException::withMessages(['scheduled_date' => ['Choose today or a later date.']]);
        }

        return $this->change($registrar, $visit, 'scheduled', function (StudentAccountVisitRequest $locked) use ($date, $time): void {
            $locked->forceFill(['scheduled_date' => $date, 'scheduled_time' => $time, 'decline_reason' => null]);
        });
    }

    public function decline(User $registrar, StudentAccountVisitRequest $visit, string $reason): StudentAccountVisitRequest
    {
        return $this->change($registrar, $visit, 'declined', function (StudentAccountVisitRequest $locked) use ($reason): void {
            $locked->forceFill(['decline_reason' => trim($reason)]);
        });
    }

    /** Resolving means the ID was checked in person and the recorded email is corrected now. */
    public function resolve(User $registrar, StudentAccountVisitRequest $visit, string $email): StudentAccountVisitRequest
    {
        return $this->change($registrar, $visit, 'resolved', function (StudentAccountVisitRequest $locked) use ($registrar, $email): void {
            $student = $locked->student_id ? Student::query()->find($locked->student_id) : null;
            if ($student === null) {
                throw ValidationException::withMessages(['student' => ['No Student record has this student number. Decline the visit with a reason instead.']]);
            }
            $blocker = $this->activation->correctionBlocker($student);
            if ($blocker !== null) {
                throw ValidationException::withMessages(['student' => [$blocker.' Decline the visit with a reason instead.']]);
            }
            $this->activation->correctEmail($registrar, $student, $email, 'Visit '.self::shortCode($locked->reference));
            $locked->forceFill([
                'corrected_email' => mb_strtolower(trim($email)),
                'identity_checked_by_user_id' => $registrar->id,
                'identity_checked_at' => now(),
            ]);
        });
    }

    /** Requests nobody handled close themselves a week after the date they were for. */
    public function expireStale(): int
    {
        $cutoff = CarbonImmutable::now(self::TIMEZONE)->subDays(self::EXPIRE_AFTER_DAYS)->toDateString();

        return StudentAccountVisitRequest::query()->where(fn ($query) => $query
            ->where(fn ($requested) => $requested->where('status', 'requested')->where('preferred_date', '<', $cutoff))
            ->orWhere(fn ($scheduled) => $scheduled->where('status', 'scheduled')->where('scheduled_date', '<', $cutoff)))
            ->update(['status' => 'expired', 'updated_at' => now()]);
    }

    /**
     * Open requests for the Registrar, today's visits first, each with what the Student number
     * matches and whether its email can be corrected.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function queue(): Collection
    {
        $this->expireStale();
        $today = self::today();
        $visits = StudentAccountVisitRequest::query()->whereIn('status', self::OPEN)
            ->with(['student.user.role', 'student.userProfile'])->orderBy('id')->get();
        $openPerNumber = $visits->countBy('student_number');

        return $visits->map(function (StudentAccountVisitRequest $visit) use ($today, $openPerNumber): array {
            $student = $visit->student;
            $blocker = $student ? $this->activation->correctionBlocker($student) : 'No Student record has this student number.';
            $date = $visit->status === 'scheduled' ? $visit->scheduled_date?->toDateString() : $visit->preferred_date?->toDateString();

            return [
                ...$this->publicData($visit),
                'id' => $visit->id,
                'contact_email' => $visit->contact_email,
                'created_at' => $visit->created_at?->toISOString(),
                'student' => $student ? [
                    'id' => $student->id,
                    'name' => trim(($student->userProfile?->first_name ?? '').' '.($student->userProfile?->last_name ?? '')),
                    'recorded_email' => $student->userProfile?->email,
                ] : null,
                'can_correct_email' => $blocker === null,
                'correction_blocker' => $blocker,
                'other_open_requests' => $openPerNumber[$visit->student_number] - 1,
                'sort_key' => ($visit->status === 'scheduled' && $date === $today ? '0' : ($date < $today ? '1' : '2')).$date.str_pad((string) $visit->id, 10, '0', STR_PAD_LEFT),
            ];
        })->sortBy('sort_key')->values()->map(fn (array $row): array => collect($row)->except('sort_key')->all());
    }

    /** @return array<string, mixed> What anyone holding the reference may see: no contact email. */
    public function publicData(StudentAccountVisitRequest $visit): array
    {
        $scheduled = $visit->scheduled_date?->toDateString();

        return [
            'reference' => $visit->reference,
            'short_code' => self::shortCode($visit->reference),
            'status' => $visit->status,
            'student_number' => $visit->student_number,
            'full_name' => $visit->full_name,
            'preferred_date' => $visit->preferred_date?->toDateString(),
            'preferred_time' => $visit->preferred_time,
            'scheduled_date' => $scheduled,
            'scheduled_time' => $visit->scheduled_time ? substr((string) $visit->scheduled_time, 0, 5) : null,
            'is_today' => $visit->status === 'scheduled' && $scheduled === self::today(),
            'decline_reason' => $visit->status === 'declined' ? $visit->decline_reason : null,
        ];
    }

    private function change(User $registrar, StudentAccountVisitRequest $visit, string $status, callable $apply): StudentAccountVisitRequest
    {
        $updated = DB::transaction(function () use ($registrar, $visit, $status, $apply): StudentAccountVisitRequest {
            $locked = StudentAccountVisitRequest::query()->lockForUpdate()->findOrFail($visit->id);
            if (! in_array($locked->status, self::OPEN, true)) {
                abort(409, 'This visit request is already closed. Reload the list.');
            }
            $apply($locked);
            $locked->forceFill(['status' => $status, 'handled_by_user_id' => $registrar->id, 'handled_at' => now()])->save();

            return $locked;
        });
        $this->notify($updated, $status);

        return $updated->fresh();
    }

    /** E-mail the requester; a delivery failure never undoes the change. */
    private function notify(StudentAccountVisitRequest $visit, string $event): void
    {
        try {
            Mail::to($visit->contact_email)->send(new StudentAccountVisitMail($visit, $event, $this->publicData($visit), self::checkUrl($visit->reference)));
        } catch (\Throwable $exception) {
            Log::warning('Account visit email delivery failed.', ['visit_id' => $visit->id, 'event' => $event, 'exception' => $exception::class]);
        }
    }

    public static function checkUrl(string $reference): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/#/login?visit='.$reference;
    }
}
