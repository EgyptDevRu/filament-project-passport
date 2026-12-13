<?php

namespace EgyptDevRu\FilamentProjectPassport\Support;

/**
 * Installation check result from a license payload (same cache as Status).
 *
 * Driven by `is_official` (and undefined/error → unknown), not `domain_verified`.
 */
final class InstallationStatus
{
    public const string VERIFIED = 'verified';

    public const string UNVERIFIED = 'unverified';

    public const string UNKNOWN = 'unknown';

    /**
     * @param  array<string, mixed>  $license
     */
    public static function resolve(array $license): string
    {
        if (LicenseErrorCode::isUndefinedStatus($license)) {
            return self::UNKNOWN;
        }

        return (bool) ($license['is_official'] ?? false)
            ? self::VERIFIED
            : self::UNVERIFIED;
    }

    /**
     * @param  array<string, mixed>  $license
     */
    public static function isVerified(array $license): bool
    {
        return self::resolve($license) === self::VERIFIED;
    }

    /**
     * @param  array<string, mixed>  $license
     */
    public static function isUnverified(array $license): bool
    {
        return self::resolve($license) === self::UNVERIFIED;
    }

    /**
     * @param  array<string, mixed>  $license
     */
    public static function isUnknown(array $license): bool
    {
        return self::resolve($license) === self::UNKNOWN;
    }

    /**
     * @param  array<string, mixed>|string  $licenseOrStatus
     */
    public static function label(array|string $licenseOrStatus): string
    {
        $status = is_string($licenseOrStatus)
            ? $licenseOrStatus
            : self::resolve($licenseOrStatus);

        return match ($status) {
            self::VERIFIED => 'Installation verified',
            self::UNVERIFIED => 'Unverified installation',
            default => 'Unknown',
        };
    }
}
