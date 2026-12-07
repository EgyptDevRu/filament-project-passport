<?php

namespace EgyptDevRu\FilamentProjectPassport\Support\Connectivity;

/**
 * Host apps can detect a Passport build that ships connectivity (vs outdated installs).
 */
class Connectivity
{
    public static function isAvailable(): bool
    {
        return class_exists(SpeedProbe::class);
    }

    public static function isEnabled(): bool
    {
        return self::isAvailable()
            && (bool) config('filament-project-passport.connectivity.enabled', false);
    }
}
