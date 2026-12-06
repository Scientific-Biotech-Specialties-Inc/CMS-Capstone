<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AuthService
{
    protected string $baseUrl;

    public function __construct()
    {
        $this->baseUrl = self::resolveAuthBaseUrl();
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

    /**
     * Verify a token with auth-service (/internal/verify-token).
     */
    public function verifyToken(string $token): ?array
    {
        try {
            $response = Http::withHeaders([
                'Accept' => 'application/json',
                'X-Internal-Service' => 'contract-management', // For auditing
                'X-Internal-Secret' => env('INTERNAL_SERVICE_SECRET'),
            ])->post("{$this->baseUrl}/internal/verify-token", [
                'token' => $token,
            ]);

            if ($response->successful()) {
                return $response->json();
            }

            Log::warning('Auth verification failed', [
                'status' => $response->status(),
                'response' => $response->body()
            ]);

            return null;
        } catch (\Exception $e) {
            Log::error('Auth service connection error', [
                'message' => $e->getMessage()
            ]);
            return null;
        }
    }

    /**
     * Proxy user creation to the auth-service.
     */
    public function createUser(array $data, string $token, ?string $sessionId = null): ?array
    {
        try {
            $response = Http::withHeaders([
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $token,
                'X-Session-ID' => ($sessionId ?: request()->header('X-Session-ID') ?: request()->cookie('session_id')) ?: '',
                'X-Internal-Service' => 'contract-management-admin',
            ])->post("{$this->baseUrl}/admin/users", $data);

            return $response->successful() ? $response->json() : [
                'error' => true, 
                'status' => $response->status(), 
                'message' => $response->json('message') ?? 'Failed to create user',
                'errors' => $response->json('errors') ?? []
            ];
        } catch (\Exception $e) {
            Log::error('Auth service creation error', ['message' => $e->getMessage()]);
            return ['error' => true, 'message' => 'Connection failed'];
        }
    }
    /**
     * Fetch multiple users by IDs from auth-service.
     */
    public function getUsersBatch(array $ids): array
    {
        if (empty($ids)) return [];

        try {
            $idsString = implode(',', $ids);
            $response = Http::withHeaders([
                'Accept' => 'application/json',
                'X-Internal-Service' => 'contract-management',
                'X-Internal-Secret' => env('INTERNAL_SERVICE_SECRET'),
            ])->get("{$this->baseUrl}/internal/users-batch", [
                'ids' => $idsString,
            ]);

            if ($response->successful()) {
                return $response->json('data') ?? [];
            }

            Log::warning('Auth service getUsersBatch failed', [
                'status' => $response->status(),
                'response' => $response->body()
            ]);

            return [];
        } catch (\Exception $e) {
            Log::error('Auth service connection error in getUsersBatch', [
                'message' => $e->getMessage()
            ]);
            return [];
        }
    }

    /**
     * Fetch SBSI branches from auth-service internal endpoint.
     *
     * @return array<int, string>
     */
    public function getBranches(): array
    {
        try {
            $secret = config('services.ts.internal_secret') ?: config('services.vendor.secret');
            $response = Http::connectTimeout(3)->timeout(5)->withHeaders([
                'Accept' => 'application/json',
                'X-Internal-Service' => 'contract-management',
                'X-Internal-Secret' => (string) $secret,
            ])->get("{$this->baseUrl}/internal/branches");

            if ($response->successful()) {
                $branches = collect($response->json('data') ?? [])
                    ->pluck('name')
                    ->filter(fn ($name) => is_string($name) && trim($name) !== '')
                    ->values()
                    ->all();

                return $branches !== [] ? $branches : ['Main Office'];
            }

            Log::warning('Auth service getBranches failed', [
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            return ['Main Office'];
        } catch (\Throwable $e) {
            Log::error('Auth service connection error in getBranches', [
                'message' => $e->getMessage(),
            ]);

            return ['Main Office'];
        }
    }

    /**
     * Verify the authenticated actor's password against auth-service
     * (/api/verify-password) before sensitive workflow edits.
     *
     * @return array{ok:bool,status:int,message:string}
     */
    public function verifyPassword(string $password, string $token, ?string $sessionId = null): array
    {
        try {
            $headers = [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $token,
                'X-Internal-Service' => 'contract-management',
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
                'ok' => false,
                'status' => $response->status() === 400 ? 422 : $response->status(),
                'message' => $response->json('message') ?? 'Invalid password.',
            ];
        } catch (\Throwable $e) {
            Log::error('Auth service connection error in verifyPassword', [
                'message' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'status' => 502,
                'message' => 'Could not verify password with authentication service.',
            ];
        }
    }
}

