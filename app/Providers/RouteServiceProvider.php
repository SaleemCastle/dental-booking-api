<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/dashboard';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('patient-auth', function (Request $request) {
            $identity = $request->input('email');
            $identityKey = is_string($identity)
                ? hash_hmac('sha256', strtolower(trim($identity)), (string) config('app.key'))
                : 'none';

            return [
                Limit::perMinute(max(1, (int) config('patient_portal.auth_throttle_per_minute', 5)))->by('patient-auth-ip:'.$request->ip()),
                Limit::perMinute(max(1, (int) config('patient_portal.auth_throttle_per_minute', 5)))->by('patient-auth-identity:'.$identityKey),
            ];
        });

        $this->routes(function () {
            // Provider callbacks use signatures, without browser sessions, CSRF or per-user API throttles.
            Route::post('api/webhooks/handypay/{endpoint}', \App\Http\Controllers\Api\PaymentWebhookController::class)
                ->whereUuid('endpoint');

            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}
