<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Disables the provisional login outside local/testing (D-058 / P-32).
 *
 * The endpoint is a temporary development unblock measure. In production it
 * must be indistinguishable from a route that does not exist, so the check
 * runs before validation and rate limiting and raises the standard 404
 * NOT_FOUND envelope.
 */
final class EnsureProvisionalLoginEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('features.provisional_login_enabled'), 404);

        return $next($request);
    }
}
