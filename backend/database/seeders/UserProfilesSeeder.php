<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\DevelopmentOnlySeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

class UserProfilesSeeder extends Seeder
{
    use DevelopmentOnlySeeder;

    public function run(): void
    {
        $this->ensureDevelopmentEnvironment();
        foreach ([

            // Guest
            [
                'username' => 'ken',
                'first_name' => 'Juan',
                'middle_name' => null,
                'last_name' => 'Santos',
                'suffix' => null,
                'gender' => 'Male',
                'birth_date' => null,
                'civil_status' => 'Single',
                'email' => null,
                'contact_number' => null,
                'address' => 'Sample Street, Sample City',
                'profile_photo' => null,
                'nationality' => 'Filipino',
                'created_at' => now(),
                'updated_at' => now(),
            ],

            // Admin
            [
                'username' => 'admin',
                'first_name' => 'System',
                'middle_name' => null,
                'last_name' => 'Administrator',
                'suffix' => null,
                'gender' => 'Prefer not to say',
                'birth_date' => null,
                'civil_status' => null,
                'email' => null,
                'contact_number' => null,
                'address' => null,
                'profile_photo' => null,
                'nationality' => 'Filipino',
                'created_at' => now(),
                'updated_at' => now(),
            ],

            // Registrar
            [
                'username' => 'registrar1',
                'first_name' => 'Maria',
                'middle_name' => 'Santos',
                'last_name' => 'Cruz',
                'suffix' => null,
                'gender' => 'Female',
                'birth_date' => '1990-03-15',
                'civil_status' => 'Single',
                'email' => null,
                'contact_number' => '09171234567',
                'address' => 'Sample Street, Sample City',
                'profile_photo' => null,
                'nationality' => 'Filipino',
                'created_at' => now(),
                'updated_at' => now(),
            ],

            // Professor
            [
                'username' => 'professor1',
                'first_name' => 'Juan',
                'middle_name' => 'Dela',
                'last_name' => 'Reyes',
                'suffix' => null,
                'gender' => 'Male',
                'birth_date' => '1988-07-20',
                'civil_status' => 'Married',
                'email' => null,
                'contact_number' => '09181234567',
                'address' => 'Sample Street, Sample City',
                'profile_photo' => null,
                'nationality' => 'Filipino',
                'created_at' => now(),
                'updated_at' => now(),
            ],

            // Student
            [
                'username' => 'student1',
                'first_name' => 'John',
                'middle_name' => 'A.',
                'last_name' => 'Doe',
                'suffix' => null,
                'gender' => 'Male',
                'birth_date' => '2005-01-10',
                'civil_status' => 'Single',
                'email' => null,
                'contact_number' => '09191234567',
                'address' => 'Sample Street, Sample City',
                'profile_photo' => null,
                'nationality' => 'Filipino',
                'created_at' => now(),
                'updated_at' => now(),
            ],

        ] as $profile) {
            $username = $profile['username'];
            unset($profile['username']);
            $profile['email'] = self::accountEmail($username);
            $userId = DB::table('users')->where('username', $username)->value('id');
            if (! $userId) {
                throw new LogicException("Development user {$username} must exist before its profile is seeded.");
            }
            DB::table('user_profiles')->updateOrInsert(
                ['user_id' => $userId],
                $profile,
            );
        }
    }

    /**
     * Development account emails come from the local .env, never from the repository.
     * With VALIDATION_DATA_EMAIL set, student1 uses that inbox as is (Google sign-in matches it)
     * and every other account gets a unique "+username" address delivered to the same inbox.
     * Without it, each account gets a non-deliverable username@example.test address.
     */
    public static function accountEmail(string $username): string
    {
        // Also rejects an invalid VALIDATION_DATA_EMAIL before anything is written.
        $tagged = LargeDatasetSeeder::validationEmail($username);
        if ($tagged === null) {
            return $username.'@example.test';
        }

        return $username === 'student1' ? strtolower(trim((string) env('VALIDATION_DATA_EMAIL'))) : $tagged;
    }
}
