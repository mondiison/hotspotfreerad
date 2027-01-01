<?php

namespace App\Providers;

use App\Http\Responses\PasskeyLoginResponse;
use App\Models\User;
use App\Services\SecurityActivityService;
use App\Support\DisplayTime;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse as PasskeyLoginResponseContract;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PasskeyLoginResponseContract::class, PasskeyLoginResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->registerRateLimiters();
        $this->warnIfDebugModeIsOnInProduction();
        $this->registerDisplayTimeMacro();

        Passkeys::authorizeLoginUsing(function ($request, User $user, Passkey $passkey): bool {
            if (! $user->is_active) {
                return false;
            }

            $user->loadMissing('tenant');

            return ! $user->isTenantAdmin() || (bool) $user->tenant?->is_active;
        });

        Event::listen(PasskeyRegistered::class, function (PasskeyRegistered $event): void {
            if (! $event->user instanceof User) {
                return;
            }

            app(SecurityActivityService::class)->log(
                $event->user,
                'passkey_registered',
                'Passkey registered: '.$event->passkey->name.'.',
                [
                    'passkey_id' => $event->passkey->id,
                    'passkey_name' => $event->passkey->name,
                    'authenticator' => $event->passkey->authenticator,
                ]
            );
        });

        Event::listen(PasskeyVerified::class, function (PasskeyVerified $event): void {
            if (! $event->user instanceof User) {
                return;
            }

            app(SecurityActivityService::class)->log(
                $event->user,
                'passkey_login',
                'Signed in with passkey: '.$event->passkey->name.'.',
                [
                    'passkey_id' => $event->passkey->id,
                    'passkey_name' => $event->passkey->name,
                    'authenticator' => $event->passkey->authenticator,
                ]
            );
        });
    }

    /**
     * `$date->displayTz()` -- a copy in the viewer's time zone, for display
     * only (App\Support\DisplayTime, international step 2c). Named
     * displayTz because Carbon already has local() and tz().
     */
    private function registerDisplayTimeMacro(): void
    {
        $macro = function (?string $zone = null) {
            /** @var CarbonInterface $this */
            return $this->copy()->setTimezone($zone ?: DisplayTime::zone());
        };

        Carbon::macro('displayTz', $macro);
        CarbonImmutable::macro('displayTz', $macro);
    }

    /**
     * Security audit (2026-12-12): confirmed via grep -- no throttle
     * middleware anywhere on the web login or the operator mobile
     * /api/login, and no RateLimiter::for() definitions at all in this
     * codebase, meaning unlimited password-guessing attempts against
     * every admin/tenant account. Keyed by email+IP (not IP alone) so one
     * attacker can't lock out every account sharing that IP (a shared
     * office/NAT), and transliterated the same way Laravel's own
     * Breeze/Fortify scaffolding does. The customer app's own OTP
     * register/resend-otp/login routes already had a plain IP-based
     * throttle (routes/api_customer.php) before this pass -- left as-is,
     * not migrated onto this named limiter, since OTP flows don't have a
     * stable "account identifier" to key on before the OTP itself exists.
     */
    private function registerRateLimiters(): void
    {
        RateLimiter::for('login', function (Request $request): Limit {
            $throttleKey = Str::transliterate(Str::lower((string) $request->input('email')).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        // Keyed on the session's own pending two-factor user id (stable for
        // the whole challenge, present before the request is even
        // validated) rather than IP alone -- falls back to IP only if that
        // session value is somehow already gone (e.g. a stale/expired
        // challenge), which still throttles something rather than nothing.
        RateLimiter::for('two-factor', function (Request $request): Limit {
            $key = $request->session()->get('login.two_factor_user_id') ?? $request->ip();

            return Limit::perMinute(10)->by('two-factor|'.$key);
        });

        // Queued email (2026-12-28), see App\Notifications\Concerns\ThrottlesMail.
        RateLimiter::for('outgoing-mail', fn (): Limit => Limit::perMinute(max(1, (int) config('mail.per_minute', 6))));
    }

    /**
     * Security audit (2026-12-12): .env.example ships APP_DEBUG=true, and
     * there's no code-level guard against a production .env silently
     * inheriting that -- every unhandled error would then leak a full
     * stack trace plus config values (including secrets) straight to the
     * browser. This can't fix a misconfigured .env by itself, but it
     * makes the mistake loud instead of silent: once per 6 hours (so it
     * can't spam the log on every request), a CRITICAL line is written
     * that's impossible to miss in any log-monitoring setup.
     */
    private function warnIfDebugModeIsOnInProduction(): void
    {
        if (! app()->isProduction() || ! config('app.debug')) {
            return;
        }

        Cache::remember('security_debug_mode_warning_logged', now()->addHours(6), function (): bool {
            Log::critical('APP_DEBUG is true while APP_ENV is production -- this leaks stack traces and config values (including secrets) to every visitor who triggers an error. Set APP_DEBUG=false in .env immediately.');

            return true;
        });
    }
}
