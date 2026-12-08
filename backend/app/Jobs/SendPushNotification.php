<?php

namespace App\Jobs;

use App\Models\PushDeviceToken;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** One push to every Android phone of one user, through the FCM HTTP v1 API. */
class SendPushNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    /** @param array<string, string> $data */
    public function __construct(
        public int $userId,
        public string $title,
        public string $body,
        public array $data = [],
    ) {}

    public function handle(): void
    {
        $projectId = (string) config('services.fcm.project_id');
        $accessToken = $this->accessToken();
        $timeout = (int) config('services.fcm.timeout', 10);

        PushDeviceToken::query()->where('user_id', $this->userId)->get()->each(function (PushDeviceToken $device) use ($projectId, $accessToken, $timeout): void {
            $response = Http::withToken($accessToken)->timeout($timeout)
                ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", ['message' => [
                    'token' => $device->token,
                    'notification' => ['title' => $this->title, 'body' => $this->body],
                    'data' => $this->data,
                    'android' => ['priority' => 'high', 'notification' => ['color' => '#0F7650', 'channel_id' => 'cdm_updates']],
                ]]);

            if ($response->successful()) {
                return;
            }
            // The app was uninstalled or the token rotated: forget it instead of retrying forever.
            $code = (string) data_get($response->json(), 'error.details.0.errorCode', '');
            if ($response->status() === 404 || in_array($code, ['UNREGISTERED', 'INVALID_ARGUMENT'], true)) {
                $device->delete();

                return;
            }
            if ($response->status() === 401) {
                Cache::forget($this->cacheKey());
            }
            // Not retried: a retry would repeat the notice on the user's other phones.
            Log::warning('Push notification was not delivered to one phone.', ['user_id' => $this->userId, 'status' => $response->status(), 'code' => $code]);
        });
    }

    public function failed(?\Throwable $exception): void
    {
        Log::warning('Push notification was not delivered.', ['user_id' => $this->userId, 'error' => $exception?->getMessage()]);
    }

    /** OAuth access token for the service account (JWT bearer grant), cached for 50 minutes. */
    private function accessToken(): string
    {
        return Cache::remember($this->cacheKey(), now()->addMinutes(50), function (): string {
            $account = json_decode((string) file_get_contents((string) config('services.fcm.credentials')), true);
            if (! is_array($account) || empty($account['client_email']) || empty($account['private_key'])) {
                throw new RuntimeException('The Firebase service-account file is not valid.');
            }

            $now = time();
            $encode = fn (array $part): string => rtrim(strtr(base64_encode((string) json_encode($part)), '+/', '-_'), '=');
            $unsigned = $encode(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$encode([
                'iss' => $account['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => $now,
                'exp' => $now + 3600,
            ]);
            if (! openssl_sign($unsigned, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('The Firebase service-account key could not sign.');
            }
            $assertion = $unsigned.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');

            $response = Http::asForm()->timeout((int) config('services.fcm.timeout', 10))->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ])->throw();

            return (string) $response->json('access_token');
        });
    }

    private function cacheKey(): string
    {
        return 'fcm-access-token|'.config('services.fcm.project_id');
    }
}
