<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Verifies user bearer tokens against auth-service, matching the pattern
 * already used by contract-management/notification's AuthService +
 * AuthenticateInternal middleware.
 */
class AuthService
{
    protected string $baseUrl;
    protected string $secret;

    public function __construct()
    {
        $this->baseUrl = self::resolveAuthBaseUrl();
        $this->secret  = (string) (env('INTERNAL_SERVICE_SECRET') ?: config('app.internal_service_secret', ''));
    }

    public static function resolveAuthBaseUrl(): string
    {
        $raw = trim((string) (config('services.auth.url') ?: env('AUTH_SERVICE_URL') ?: 'https://sbsi.tech'));
        $trimmed = rtrim($raw, '/');
        if ($trimmed === '') {
            return 'https://sbsi.tech/api';
        }

        return str_ends_with($trimmed, '/api') ? $trimmed : "{$trimmed}/api";
    }

    public function verifyToken(string $token): ?array
    {
        try {
            $response = Http::withHeaders([
                'Accept'              => 'application/json',
                'X-Internal-Service'  => 'ai-service',
                'X-Internal-Secret'   => $this->secret,
            ])->post("{$this->baseUrl}/internal/verify-token", [
                'token' => $token,
            ]);

            return $response->successful() ? $response->json() : null;
        } catch (\Exception $e) {
            Log::error('Auth service connection error in ai-service', ['message' => $e->getMessage()]);
            return null;
        }
    }
}
