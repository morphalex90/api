<?php

declare(strict_types=1);

namespace App\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

final class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureRateLimiting();
    }

    /**
     * Rate limiters for API route groups. Keyed by client IP, which is the real
     * visitor IP thanks to the trusted Cloudflare proxies in bootstrap/app.php.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('machiavelli', fn (Request $request): Limit => Limit::perMinute(120)->by($request->ip()));

        // A scan page fires 8 step requests, so the general limit is generous.
        RateLimiter::for('tools', fn (Request $request): Limit => Limit::perMinute(120)->by($request->ip()));

        // Each scan makes outgoing requests to third-party sites: keep it tight.
        RateLimiter::for('tools-scan', fn (Request $request): array => [
            Limit::perMinute(5)->by('minute:' . $request->ip()),
            Limit::perDay(100)->by('day:' . $request->ip()),
        ]);

        RateLimiter::for('tools-star', fn (Request $request): Limit => Limit::perMinute(5)->by($request->ip()));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
