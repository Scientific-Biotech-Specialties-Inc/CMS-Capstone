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

    public function verifyToken(string $token): ?array
    {
        try {
            $response = Http::withHeaders([
                'Accept' => 'application/json',
                'X-Internal-Service' => 'search',
                'X-Internal-Secret' => (string) env('INTERNAL_SERVICE_SECRET', ''),
            ])->post("{$this->baseUrl}/internal/verify-token", [
                'token' => $token,
            ]);

            if ($response->successful()) {
                return $response->json();
            }

            return null;
        } catch (\Exception $e) {
            Log::error('Auth service connection error in search', ['message' => $e->getMessage()]);
            return null;
        }
    }
}
