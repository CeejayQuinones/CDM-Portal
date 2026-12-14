<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiAuthenticationResponseTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_api_returns_json_unauthorized_without_json_accept_header(): void
    {
        $this->get('/api/students', ['Accept' => 'text/html', 'X-CDM-Client' => 'desktop'])
            ->assertUnauthorized()
            ->assertJsonPath('success', false);
    }
}
