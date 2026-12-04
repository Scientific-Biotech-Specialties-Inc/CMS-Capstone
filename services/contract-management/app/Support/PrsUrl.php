<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Backwards-compatible PRS URL helper delegating to IntegrationUrl.
 */
final class PrsUrl
{
    public static function resolve(string $explicitUrl, string $baseUrl, string $integrationPath): string
    {
        return IntegrationUrl::resolve($explicitUrl, $baseUrl, $integrationPath);
    }

    /**
     * @return array<string, string>
     */
    public static function headers(string $token, string $targetUrl, string ...$extra): array
    {
        return IntegrationUrl::headers($token, $targetUrl);
    }
}
