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

    /**
     * Verify the acting admin's password with auth-service (/api/verify-password)
     * before allowing sensitive changes such as playbook clause edits.
     *
     * @return array{ok:bool,status:int,message:string}
     */
    public function verifyPassword(string $password, string $token, ?string $sessionId = null): array
    {
        try {
            $headers = [
                'Accept'             => 'application/json',
                'Authorization'      => 'Bearer ' . $token,
                'X-Internal-Service' => 'ai-service',
            ];
            if ($sessionId) {
                $headers['X-Session-ID'] = $sessionId;
            }

            $response = Http::withHeaders($headers)
                ->timeout(8)
                ->post("{$this->baseUrl}/verify-password", [
                    'password' => $password,
                ]);

            if ($response->successful() && ($response->json('valid') ?? true)) {
                return ['ok' => true, 'status' => 200, 'message' => 'Password verified.'];
            }

            return [
                'ok'      => false,
                'status'  => $response->status() === 400 ? 422 : $response->status(),
                'message' => $response->json('message') ?? 'Invalid password.',
            ];
        } catch (\Throwable $e) {
            Log::error('Auth service verifyPassword connection error in ai-service', ['message' => $e->getMessage()]);
            return [
                'ok'      => false,
                'status'  => 502,
                'message' => 'Could not verify password with authentication service.',
            ];
        }
    }
}
