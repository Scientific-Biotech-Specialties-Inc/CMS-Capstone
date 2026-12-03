<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates internal service-to-service calls via the shared
 * X-Internal-Secret header, matching the inline check already used by
 * InternalAuditController and the equivalent middleware in
 * contract-management/ai-service.
 */
class ValidateInternalSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $provided = (string) ($request->header('X-Internal-Secret') ?? '');
        $candidates = array_values(array_unique(array_filter([
            (string) config('services.internal.secret', ''),
            (string) config('services.serms.secret', ''),
            (string) env('INTERNAL_SERVICE_SECRET', ''),
            (string) env('SERMS_INTERNAL_SECRET', ''),
        ], fn (string $v): bool => $v !== '')));

        // Constant-time comparison: prevents byte-by-byte timing attacks
        // against the shared internal service secret.
        $matched = false;
        foreach ($candidates as $secret) {
            if (hash_equals($secret, $provided)) {
                $matched = true;
                break;
            }
        }

        if (!$matched) {
            return response()->json(['message' => 'Unauthorized internal request.'], 401);
        }

        return $next($request);
    }
}
