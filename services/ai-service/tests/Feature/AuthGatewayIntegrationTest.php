<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AuthService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class AuthGatewayIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['auth.internal'])->get('/api/_test/auth-check', function (Request $request) {
            return response()->json([
                'auth_id'          => $request->input('auth_id'),
                'auth_role'        => $request->input('auth_role'),
                'auth_permissions' => $request->input('auth_permissions'),
            ]);
        });
    }

    public function test_authenticates_bearer_and_cookie_tokens_via_normalized_auth_url(): void
    {
        config(['services.auth.url' => 'https://sbsi.tech']);
        $this->assertSame('https://sbsi.tech/api', AuthService::resolveAuthBaseUrl());

        Http::fake([
            'https://sbsi.tech/api/internal/verify-token' => Http::response([
                'valid' => true,
                'user'  => [
                    'id'          => 123,
                    'role'        => 'Admin',
                    'department'  => 'Sales & Marketing',
                    'permissions' => ['cms.contracts.view'],
                ],
            ], 200),
        ]);

        $this->withHeaders(['Authorization' => 'Bearer header.payload.signature'])
            ->getJson('/api/_test/auth-check')
            ->assertStatus(200)
            ->assertJson([
                'auth_id'          => 123,
                'auth_role'        => 'Admin',
                'auth_permissions' => ['cms.contracts.view'],
            ]);

        $this->withCredentials()
            ->withUnencryptedCookie('access_token', 'header.payload.signature')
            ->getJson('/api/_test/auth-check')
            ->assertStatus(200)
            ->assertJson([
                'auth_id'          => 123,
                'auth_role'        => 'Admin',
                'auth_permissions' => ['cms.contracts.view'],
            ]);
    }
}
