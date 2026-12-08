<?php

namespace App\Providers;

use App\Models\Admission\AdmissionApplicant;
use App\Models\Admission\AdmissionCycle;
use App\Policies\Admission\AdmissionApplicantPolicy;
use App\Policies\Admission\AdmissionCyclePolicy;
use App\Services\Enrollment\DatabaseEnrollmentPeriods;
use App\Services\Enrollment\EnrollmentPeriodResolver;
use App\Support\SanctumIdleTimeout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(EnrollmentPeriodResolver::class, DatabaseEnrollmentPeriods::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(AdmissionApplicant::class, AdmissionApplicantPolicy::class);
        Gate::policy(AdmissionCycle::class, AdmissionCyclePolicy::class);

        // Admission status changes and published exam results reach the applicant's phone.
        \App\Services\Push\AdmissionPushes::register();

        // Runs before Sanctum records the token as used: an idle website token is refused and removed.
        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $token, bool $isValid): bool {
            if ($isValid && SanctumIdleTimeout::isIdle($token)) {
                $token->delete();

                return false;
            }

            return $isValid;
        });

        $this->registerPublicFormLimits();
    }

    /**
     * Limits for the signed-out forms. A plain throttle:N,1 counts every signed-out request from one
     * IP address together, so a classroom or office behind one address locked itself out after a few
     * sign-ins. Each form now has its own counter, keyed by the account it is for, plus a looser cap
     * per address. Since there is no robot check, these are the protection against guessing and spam.
     */
    private function registerPublicFormLimits(): void
    {
        // Text fields only: an array or object sent in their place counts as empty (the form request then answers 422).
        $field = function (Request $request, string $name): string {
            $value = $request->input($name);

            return is_scalar($value) ? mb_strtolower(trim((string) $value)) : '';
        };
        $ip = fn (Request $request): string => (string) $request->ip();
        $failed = fn ($response): bool => $response->getStatusCode() >= 400;
        // Daily caps per e-mail address count only requests that were accepted (and so sent mail): a
        // mistyped form, or someone sending invalid requests with another person's address, uses none.
        $sent = fn ($response): bool => $response->isSuccessful();
        // Forms that e-mail an address the visitor types: kept tight per network address (each form has
        // its own counter, so a class still fits) so one address cannot use up the school's mail quota.
        $mailingFromOneAddress = fn (Request $request): array => [
            Limit::perMinute(10)->by('mail-minute|'.$ip($request)),
            Limit::perHour(60)->by('mail-hour|'.$ip($request)),
        ];

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by($field($request, 'username').'|'.$ip($request)),
            // Across addresses only failed sign-ins count, so an owner's own successful sign-ins never use it up;
            // a block from someone else's guesses lasts at most the rest of that minute. It counts after each
            // answer, so it holds for guesses sent one after another (parallel ones are capped by the limits above).
            Limit::perMinute(10)->by('account|'.$field($request, 'username'))->after($failed),
            Limit::perMinute(60)->by($ip($request)),
            Limit::perHour(600)->by('hour|'.$ip($request)),
        ]);
        RateLimiter::for('login-otp-verify', fn (Request $request) => [
            Limit::perMinute(10)->by($field($request, 'challenge_id')),
            Limit::perMinute(60)->by($ip($request)),
        ]);
        RateLimiter::for('login-otp-resend', fn (Request $request) => [
            Limit::perMinute(3)->by($field($request, 'challenge_id')),
            Limit::perMinute(30)->by($ip($request)),
        ]);
        // Device keys are 64 random characters, so guessing is hopeless; these limits only stop floods.
        RateLimiter::for('device-sign-in', fn (Request $request) => [
            Limit::perMinute(10)->by('device|'.strtok($field($request, 'device_key'), '.')),
            Limit::perMinute(30)->by($ip($request)),
        ]);
        RateLimiter::for('client-errors', fn (Request $request) => [
            Limit::perMinute(10)->by('client-errors|'.$ip($request)),
            Limit::perHour(120)->by('client-errors-hour|'.$ip($request)),
        ]);
        RateLimiter::for('google-exchange', fn (Request $request) => Limit::perMinute(30)->by($ip($request)));
        RateLimiter::for('register', fn (Request $request) => [
            Limit::perMinute(5)->by($field($request, 'email')),
            Limit::perMinute(30)->by($ip($request)),
        ]);
        RateLimiter::for('email-verification-send', fn (Request $request) => [
            Limit::perMinute(3)->by($field($request, 'email')),
            Limit::perDay(20)->by('day|'.$field($request, 'email'))->after($sent),
            ...$mailingFromOneAddress($request),
        ]);
        RateLimiter::for('email-verification-verify', fn (Request $request) => [
            Limit::perMinute(5)->by($field($request, 'email')),
            Limit::perMinute(60)->by($ip($request)),
        ]);
        RateLimiter::for('student-account-send-code', fn (Request $request) => [
            Limit::perMinute(3)->by($field($request, 'student_number')),
            Limit::perDay(20)->by('day|'.$field($request, 'email'))->after($sent),
            ...$mailingFromOneAddress($request),
        ]);
        foreach (['student-account-verify', 'student-account-activate'] as $name) {
            RateLimiter::for($name, fn (Request $request) => [
                Limit::perMinute(5)->by($field($request, 'student_number')),
                Limit::perMinute(60)->by($ip($request)),
            ]);
        }
        // Every request e-mails the given address, so it also has a daily cap per address.
        RateLimiter::for('visit-request', fn (Request $request) => [
            Limit::perMinute(3)->by($field($request, 'student_number')),
            Limit::perDay(5)->by('day|'.$field($request, 'contact_email'))->after($sent),
            ...$mailingFromOneAddress($request),
        ]);
        RateLimiter::for('visit-status', fn (Request $request) => Limit::perMinute(60)->by($ip($request)));
    }
}
