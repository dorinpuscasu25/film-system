<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // This service is API-only. Fortify's web routes (/login, /register,
        // /reset-password, /two-factor-challenge …) bypassed the API's email
        // verification, rate limits and login confirmation, so none are exposed.
        Fortify::ignoreRoutes();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        $disabledView = function () {
            return response()->json([
                'message' => 'Web authentication views are disabled. Use the API endpoints instead.',
                'api_login' => '/api/v1/auth/login',
                'api_register' => '/api/v1/auth/register',
            ], 404);
        };

        Fortify::loginView($disabledView);
        Fortify::resetPasswordView($disabledView);
        Fortify::requestPasswordResetLinkView($disabledView);
        Fortify::verifyEmailView($disabledView);
        Fortify::registerView($disabledView);
        Fortify::twoFactorChallengeView($disabledView);
        Fortify::confirmPasswordView($disabledView);
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });
    }
}
