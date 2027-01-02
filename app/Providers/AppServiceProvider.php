<?php

namespace App\Providers;

use App\Domain\Risk\Contracts\IpCountryResolver;
use App\Domain\Risk\Contracts\ProxyDetector;
use App\Domain\Risk\Detectors\DatabaseIpCountry;
use App\Domain\Risk\Detectors\HeaderIpCountry;
use App\Domain\Risk\Detectors\LocalProxyCheck;
use App\Domain\Risk\Detectors\NoIpCountry;
use App\Domain\Risk\Detectors\NoProxyCheck;
use App\Domain\Risk\Enums\RiskEvent;
use App\Domain\Risk\Services\RiskSignalRecorder;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Fraud-check plug points (config/risk.php): 'off', a built-in
        // driver that needs no outside account, or a provider's class.
        $this->app->bind(ProxyDetector::class, function ($app): ProxyDetector {
            $driver = (string) config('risk.proxy.driver', 'off');

            return match ($driver) {
                'off', '' => new NoProxyCheck,
                'local' => new LocalProxyCheck(config('risk.proxy.ranges_path'), (bool) config('risk.proxy.header_heuristics', false)),
                default => self::provider($app, $driver, ProxyDetector::class),
            };
        });

        $this->app->bind(IpCountryResolver::class, function ($app): IpCountryResolver {
            $driver = (string) config('risk.geoip.driver', 'off');

            return match ($driver) {
                'off', '' => new NoIpCountry,
                'header' => new HeaderIpCountry((string) config('risk.geoip.header', 'CF-IPCountry')),
                'database' => new DatabaseIpCountry,
                default => self::provider($app, $driver, IpCountryResolver::class),
            };
        });
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @return T
     */
    private static function provider($app, string $class, string $contract): object
    {
        if (! class_exists($class) || ! is_subclass_of($class, $contract)) {
            throw new InvalidArgumentException("Fraud-check driver [{$class}] must be 'off', a built-in driver, or a class implementing {$contract}.");
        }

        return $app->make($class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Password::defaults(fn () => Password::min(8)->mixedCase()->numbers()->symbols());

        $this->configureRateLimiting();

        // Where sign-ups and logins came from (fraud checks). Task
        // submissions and withdrawals are recorded by their controllers.
        Event::listen(Registered::class, function (Registered $event): void {
            if ($event->user instanceof User) {
                app(RiskSignalRecorder::class)->record($event->user, RiskEvent::Registered, request());
            }
        });

        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof User) {
                app(RiskSignalRecorder::class)->record($event->user, RiskEvent::Login, request());
            }
        });
    }

    /**
     * Named rate limiters live here rather than in a dedicated provider,
     * since this is already the project's one place for cross-cutting
     * boot-time application configuration.
     */
    private function configureRateLimiting(): void
    {
        // Keyed primarily by the authenticated staff member's own ID, so
        // two different administrators behind the same IP never share a
        // bucket. The IP fallback only applies if this limiter is ever
        // evaluated without an authenticated user - it never is on the
        // route this protects today, since 'auth' always runs first.
        // The two-step login code screen: per pending sign-in and per IP.
        RateLimiter::for('two-factor-challenge', function (Request $request) {
            $pending = $request->session()->get('login.two_factor.id');

            return [
                Limit::perMinute(5)->by('2fa-user:'.($pending ?? 'none')),
                Limit::perMinute(20)->by('2fa-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('staff-role-changes', function (Request $request) {
            $key = $request->user()?->id ?? $request->ip();

            return Limit::perMinute(10)->by((string) $key);
        });
    }
}
