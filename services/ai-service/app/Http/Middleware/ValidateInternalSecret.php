<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates internal service-to-service calls via the shared
 * X-Internal-Secret header, matching the pattern already used by the
 * notification and contract-management services.
 */
class ValidateInternalSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.internal.secret', '');
        $provided = (string) ($request->header('X-Internal-Secret') ?? '');

        // Constant-time comparison: prevents byte-by-byte timing attacks
        // against the shared internal service secret.
        if (!$secret || !hash_equals((string) $secret, $provided)) {
            return response()->json(['message' => 'Unauthorized internal request.'], 401);
        }

        return $next($request);
    }
}
