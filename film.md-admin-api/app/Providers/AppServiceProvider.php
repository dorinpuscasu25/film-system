<?php

namespace App\Providers;

use App\Services\Payments\CyberSource\CyberSourceSdkFactory;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One SDK factory per process so tests can swap the CyberSource transport.
        $this->app->singleton(CyberSourceSdkFactory::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureAuthRateLimits();
    }

    /**
     * Brute-force protection for every unauthenticated auth endpoint.
     *
     * Several limits apply at once: per email+IP (one attacker, one account),
     * per IP (one attacker spraying many accounts) and per email (many IPs
     * hammering one account). A request is refused as soon as any is hit.
     * Behind a reverse proxy set TRUSTED_PROXIES, otherwise every visitor
     * shares the proxy's IP.
     */
    protected function configureAuthRateLimits(): void
    {
        $email = static fn (Request $request): string => strtolower(trim((string) $request->input('email')));
        $tooMany = static fn (Request $request, array $headers) => response()->json([
            'message' => 'Too many attempts. Please wait a few minutes and try again.',
        ], 429, $headers);

        RateLimiter::for('auth-login', fn (Request $request): array => [
            Limit::perMinute(5)->by('login:pair:'.$email($request).'|'.$request->ip())->response($tooMany),
            Limit::perMinute(30)->by('login:ip:'.$request->ip())->response($tooMany),
            Limit::perHour(30)->by('login:email:'.$email($request))->response($tooMany),
        ]);

        // Login code, password change and resend steps, keyed by challenge.
        RateLimiter::for('auth-challenge', fn (Request $request): array => [
            Limit::perMinute(10)->by('challenge:token:'.hash('sha256', (string) $request->input('challenge_token')))->response($tooMany),
            Limit::perMinute(30)->by('challenge:ip:'.$request->ip())->response($tooMany),
        ]);

        // Registration / reset codes and resends, keyed by the target address.
        RateLimiter::for('auth-code', fn (Request $request): array => [
            Limit::perMinute(10)->by('code:pair:'.$email($request).'|'.$request->ip())->response($tooMany),
            Limit::perMinute(30)->by('code:ip:'.$request->ip())->response($tooMany),
            Limit::perHour(20)->by('code:email:'.$email($request))->response($tooMany),
        ]);

        RateLimiter::for('auth-register', fn (Request $request): array => [
            Limit::perMinute(5)->by('register:ip:'.$request->ip())->response($tooMany),
            Limit::perHour(10)->by('register:email:'.$email($request))->response($tooMany),
        ]);

        RateLimiter::for('auth-invite', fn (Request $request): array => [
            Limit::perMinute(20)->by('invite:ip:'.$request->ip())->response($tooMany),
        ]);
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

        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if (app()->isProduction() && $event->command === 'db:seed') {
                throw new RuntimeException(
                    'Database seeding is disabled in production. Deployments may only run non-destructive migrations.',
                );
            }
        });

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
