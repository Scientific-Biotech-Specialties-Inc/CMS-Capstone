<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Resolves outbound subsystem URLs from explicit overrides or prefixed gateway
 * base URLs without producing duplicate /api segments when *_BASE_URL ends in
 * /api or /api/<service>.
 */
final class IntegrationUrl
{
    public static function resolve(string $explicitUrl, string $baseUrl, string $integrationPath): string
    {
        $explicit = trim($explicitUrl);
        if ($explicit !== '') {
            return $explicit;
        }

        $base = rtrim(trim($baseUrl), '/');
        if ($base === '') {
            return '';
        }

        $suffix = '/' . ltrim($integrationPath, '/');
        $path = (string) parse_url($base, PHP_URL_PATH);

        if (preg_match('#/api(?:/[^/]+)?$#', $path)) {
            return $base . $suffix;
        }

        return $base . '/api' . $suffix;
    }

    /**
     * @return array<string, string>
     */
    public static function headers(string $token, string $targetUrl): array
    {
        $headers = ['Accept' => 'application/json'];

        $host = strtolower((string) parse_url($targetUrl, PHP_URL_HOST));
        if ($host !== '' && str_contains($host, 'ngrok')) {
            $headers['ngrok-skip-browser-warning'] = 'true';
        }

        if ($token !== '') {
            $headers['Authorization'] = "Bearer {$token}";
            $headers['X-Integration-Secret'] = $token;
            $headers['X-Internal-Secret'] = $token;
        }

        return $headers;
    }
}
