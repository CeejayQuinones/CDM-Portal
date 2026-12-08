<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Support\ClientPlatform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class TrustedDeviceSignInTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_signed_in_phone_can_be_trusted_and_only_a_hash_of_its_key_is_stored(): void
    {
        $user = $this->user();
        $response = $this->trust($user)->assertCreated()
            ->assertJsonPath('data.device.name', 'Pixel 8');

        $key = $response->json('data.device_key');
        [$publicId, $secret] = explode('.', $key, 2);
        $device = TrustedDevice::query()->where('public_id', $publicId)->firstOrFail();
        $this->assertSame(hash('sha256', $secret), $device->secret_hash);
        $this->assertStringNotContainsString($secret, json_encode($device->toArray()));
        $this->assertTrue($device->expires_at->isAfter(now()->addDays(89)));
    }

    public function test_the_device_key_signs_in_without_an_email_code_and_gets_a_mobile_token(): void
    {
        $user = $this->user();
        $key = $this->trust($user)->json('data.device_key');

        $response = $this->signIn($key)->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonMissingPath('data.requires_otp');

        $token = PersonalAccessToken::findToken($response->json('data.token'));
        $this->assertSame([ClientPlatform::ability(ClientPlatform::MOBILE)], $token->abilities);
        $this->assertNotNull(TrustedDevice::query()->firstOrFail()->last_used_at);
        $this->assertNotNull($user->fresh()->last_login);
    }

    public function test_only_the_android_app_can_trust_a_phone_or_sign_in_with_one(): void
    {
        $user = $this->user();
        $this->trust($user, ClientPlatform::WEB)->assertForbidden();
        $key = $this->trust($user)->json('data.device_key');

        $this->signIn($key, ClientPlatform::WEB)->assertForbidden();
        $this->signIn($key, ClientPlatform::DESKTOP)->assertForbidden();
    }

    public function test_wrong_malformed_or_removed_keys_are_refused(): void
    {
        $user = $this->user();
        $key = $this->trust($user)->json('data.device_key');
        [$publicId] = explode('.', $key, 2);

        $this->signIn($publicId.'.'.str_repeat('x', 64))->assertUnauthorized();
        $this->signIn('not-a-key')->assertUnauthorized();
        $this->signIn('')->assertUnprocessable();

        $this->actingAsMobile($user)->deleteJson('/api/auth/devices/'.$publicId)->assertOk();
        $this->signIn($key)->assertUnauthorized();
    }

    public function test_an_unused_phone_expires(): void
    {
        $user = $this->user();
        $key = $this->trust($user)->json('data.device_key');

        $this->travel(91)->days();
        $this->signIn($key)->assertUnauthorized();
    }

    public function test_changing_the_password_removes_every_trusted_phone(): void
    {
        $user = $this->user();
        $key = $this->trust($user)->json('data.device_key');

        $this->actingAsMobile($user)->postJson('/api/change-password', [
            'current_password' => 'Password123!',
            'password' => 'NewPassword456!',
            'password_confirmation' => 'NewPassword456!',
        ])->assertOk();

        $this->signIn($key)->assertUnauthorized();
    }

    public function test_a_deactivated_account_cannot_sign_in_and_its_phone_is_revoked(): void
    {
        $user = $this->user();
        $key = $this->trust($user)->json('data.device_key');
        $user->forceFill(['status' => 'inactive'])->save();

        $this->signIn($key)->assertUnauthorized();
        $this->assertNotNull(TrustedDevice::query()->firstOrFail()->revoked_at);
    }

    public function test_users_see_and_remove_only_their_own_phones(): void
    {
        $owner = $this->user();
        $other = $this->user('other@example.com');
        $ownerKey = $this->trust($owner)->json('data.device_key');
        $this->trust($other);
        [$ownerDevice] = explode('.', $ownerKey, 2);

        $this->actingAsMobile($other)->getJson('/api/auth/devices')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonMissing(['id' => $ownerDevice]);
        $this->actingAsMobile($other)->deleteJson('/api/auth/devices/'.$ownerDevice)->assertOk();
        $this->signIn($ownerKey)->assertOk();
    }

    public function test_only_the_newest_five_phones_stay_trusted(): void
    {
        $user = $this->user();
        $first = $this->trust($user)->json('data.device_key');
        foreach (range(1, 5) as $ignored) {
            $this->trust($user);
        }

        $this->assertSame(5, $user->trustedDevices()->active()->count());
        $this->signIn($first)->assertUnauthorized();
    }

    public function test_desktop_only_roles_can_never_use_a_trusted_phone(): void
    {
        $registrar = $this->user('registrar@example.com', Role::REGISTRAR_STAFF);
        $device = $registrar->trustedDevices()->create([
            'public_id' => '00000000-0000-4000-8000-000000000001',
            'name' => 'Phone',
            'client' => ClientPlatform::MOBILE,
            'secret_hash' => hash('sha256', str_repeat('a', 64)),
            'expires_at' => now()->addDay(),
        ]);

        $this->signIn($device->public_id.'.'.str_repeat('a', 64))->assertForbidden();
    }

    private function trust(User $user, string $client = ClientPlatform::MOBILE)
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', [ClientPlatform::ability($client)])->plainTextToken;

        return $this->withToken($token)
            ->postJson('/api/auth/devices', ['name' => 'Pixel 8'], [ClientPlatform::HEADER => $client]);
    }

    private function signIn(string $key, string $client = ClientPlatform::MOBILE)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders([])->postJson('/api/auth/devices/sign-in', ['device_key' => $key], [ClientPlatform::HEADER => $client]);
    }

    private function actingAsMobile(User $user): self
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('test', [ClientPlatform::ability(ClientPlatform::MOBILE)])->plainTextToken;

        return $this->withToken($token)->withHeader(ClientPlatform::HEADER, ClientPlatform::MOBILE);
    }

    private function user(string $email = 'student@example.com', string $roleName = Role::STUDENT): User
    {
        $role = Role::query()->firstOrCreate(['role_name' => $roleName]);
        $user = User::factory()->create([
            'role_id' => $role->id,
            'password' => Hash::make('Password123!'),
            'status' => 'active',
        ]);
        $user->profile()->create([
            'first_name' => 'Device',
            'last_name' => 'User',
            'gender' => 'Prefer not to say',
            'email' => $email,
        ]);

        return $user;
    }
}
