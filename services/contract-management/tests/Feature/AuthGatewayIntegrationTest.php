<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class AuthGatewayIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_resolves_auth_base_url_with_api_suffix(): void
    {
        config(['services.auth.url' => 'https://sbsi.tech']);
        $this->assertSame('https://sbsi.tech/api', AuthService::resolveAuthBaseUrl());

        config(['services.auth.url' => 'https://sbsi.tech/api/']);
        $this->assertSame('https://sbsi.tech/api', AuthService::resolveAuthBaseUrl());
    }

    public function test_authenticates_bearer_passport_token_against_normalized_auth_url(): void
    {
        config(['services.auth.url' => 'https://sbsi.tech']);

        Http::fake([
            'https://sbsi.tech/api/internal/verify-token' => Http::response([
                'valid' => true,
                'user'  => [
                    'id'          => 123,
                    'email'       => 'user@example.com',
                    'role'        => 'Admin',
                    'department'  => 'Sales & Marketing',
                    'permissions' => ['cms.contracts.view'],
                ],
            ], 200),
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer header.payload.signature',
        ])->getJson('/api/contracts')->assertStatus(200);
    }

    public function test_authenticates_access_token_cookie_against_normalized_auth_url(): void
    {
        config(['services.auth.url' => 'https://sbsi.tech']);

        Http::fake([
            'https://sbsi.tech/api/internal/verify-token' => Http::response([
                'valid' => true,
                'user'  => [
                    'id'          => 123,
                    'email'       => 'user@example.com',
                    'role'        => 'Admin',
                    'permissions' => ['cms.contracts.view'],
                ],
            ], 200),
        ]);

        $this->withCredentials()
            ->withUnencryptedCookie('access_token', 'header.payload.signature')
            ->getJson('/api/contracts')
            ->assertStatus(200);
    }
}
