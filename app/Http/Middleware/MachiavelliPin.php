<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires the shared Machiavelli PIN in the X-Machiavelli-Pin header.
 * After too many wrong PINs from the same IP, further attempts are blocked for a while.
 * A global cap on wrong PINs (all IPs together) stops distributed brute force; the
 * trade-off is that while it is tripped everyone is locked out until it expires.
 */
final class MachiavelliPin
{
    public const MAX_FAILED_ATTEMPTS = 10;

    public const LOCKOUT_SECONDS = 900;

    public const GLOBAL_MAX_FAILED_ATTEMPTS = 100;

    public const GLOBAL_LOCKOUT_SECONDS = 3600;

    /** How long a verified PIN skips the (deliberately slow) bcrypt check. */
    public const VERIFIED_CACHE_SECONDS = 600;

    private const GLOBAL_LIMITER_KEY = 'machiavelli-pin:global';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $pinHash = config('services.machiavelli.pin_hash');

        if (! is_string($pinHash) || $pinHash === '') {
            return response()->json(['message' => 'PIN not configured.'], 503);
        }

        $limiterKey = 'machiavelli-pin:' . $request->ip();

        foreach ([$limiterKey => self::MAX_FAILED_ATTEMPTS, self::GLOBAL_LIMITER_KEY => self::GLOBAL_MAX_FAILED_ATTEMPTS] as $key => $maxAttempts) {
            if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
                $retryAfter = RateLimiter::availableIn($key);

                return response()->json(['message' => 'Too many wrong PINs.', 'retry_after' => $retryAfter], 429)
                    ->header('Retry-After', (string) $retryAfter);
            }
        }

        $pin = (string) $request->header('X-Machiavelli-Pin', '');

        if ($pin === '' || ! $this->isValidPin($pin, $pinHash)) {
            RateLimiter::hit($limiterKey, self::LOCKOUT_SECONDS);
            RateLimiter::hit(self::GLOBAL_LIMITER_KEY, self::GLOBAL_LOCKOUT_SECONDS);

            return response()->json(['message' => 'Invalid PIN.'], 401);
        }

        return $next($request);
    }

    /**
     * bcrypt takes ~250ms by design, too slow for every request. Once a PIN is verified,
     * remember it briefly. The cache key is an HMAC of the PIN keyed with the stored hash:
     * the PIN itself is never stored, and changing the PIN invalidates the cache at once.
     */
    private function isValidPin(string $pin, string $pinHash): bool
    {
        $cacheKey = 'machiavelli-pin-ok:' . hash_hmac('sha256', $pin, $pinHash);

        if (Cache::has($cacheKey)) {
            return true;
        }

        if (! Hash::check($pin, $pinHash)) {
            return false;
        }

        Cache::put($cacheKey, true, self::VERIFIED_CACHE_SECONDS);

        return true;
    }
}
