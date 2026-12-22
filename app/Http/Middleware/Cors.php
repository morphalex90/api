<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects requests whose Origin is not whitelisted for the given route group.
 * CORS response headers are added by Laravel's HandleCors (see config/cors.php).
 */
final class Cors
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $group): Response
    {
        /** @var list<string> $allowedOrigins */
        $allowedOrigins = config("cors.groups.{$group}", []);

        if (in_array($request->header('origin'), $allowedOrigins, true) === false) {
            return response('Unauthorized.', 401);
        }

        return $next($request);
    }
}
