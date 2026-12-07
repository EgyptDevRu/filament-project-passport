<?php

namespace EgyptDevRu\FilamentProjectPassport\Support\Connectivity;

use Filament\Facades\Filament;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Per-user (not shared-office-IP) rate limits for connectivity endpoints.
 *
 * Default Laravel throttle:N,1 keys by IP, which collapses every workstation
 * behind CGNAT / corporate NAT into one bucket.
 */
class ConnectivityThrottle
{
    public const string PING = 'filament-project-passport.connectivity.ping';

    public const string SPEED_PROBE = 'filament-project-passport.connectivity.speed-probe';

    public static function register(): void
    {
        RateLimiter::for(self::PING, static function (Request $request): Limit {
            return Limit::perMinute(60)->by(self::key($request, 'ping'));
        });

        RateLimiter::for(self::SPEED_PROBE, static function (Request $request): Limit {
            return Limit::perMinute(12)->by(self::key($request, 'probe'));
        });
    }

    public static function key(Request $request, string $bucket): string
    {
        $identity = self::authenticatedIdentity($request);

        if ($identity !== null) {
            return $bucket.':user:'.$identity;
        }

        if ($request->hasSession()) {
            $sessionId = $request->session()->getId();

            if (is_string($sessionId) && $sessionId !== '') {
                return $bucket.':session:'.$sessionId;
            }
        }

        return $bucket.':ip:'.$request->ip();
    }

    protected static function authenticatedIdentity(Request $request): ?string
    {
        try {
            if (class_exists(Filament::class) && Filament::auth()->check()) {
                $id = Filament::auth()->id();

                if ($id !== null && $id !== '') {
                    return 'filament:'.(string) $id;
                }
            }
        } catch (Throwable) {
            // Panel auth may be unavailable outside a Filament request.
        }

        $user = $request->user();

        if ($user !== null) {
            return 'web:'.(string) $user->getAuthIdentifier();
        }

        return null;
    }
}
