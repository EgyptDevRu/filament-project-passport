<?php

namespace EgyptDevRu\FilamentProjectPassport\Support\Connectivity;

use Filament\Facades\Filament;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Throwable;

class SpeedProbe
{
    public const string TITLE = 'Filament Project Passport Speed Probe File';

    public const int DEFAULT_BYTES = 1048576;

    public const int MIN_BYTES = 4096;

    public const int MAX_BYTES = 16777216;

    /**
     * Packaged probe presets (byte length → size key).
     *
     * @var array<int, string>
     */
    public const array PACKAGED_BYTES = [
        524288 => '512k',
        1048576 => '1m',
    ];

    /**
     * @var array<string, string>
     */
    public const array SIZE_LABELS = [
        '512k' => '512 KiB',
        '1m' => '1 MiB',
    ];

    public static function byteLength(?int $bytes = null): int
    {
        $value = $bytes ?? (int) config('filament-project-passport.connectivity.speed_probe_bytes', self::DEFAULT_BYTES);

        if ($value < self::MIN_BYTES) {
            return self::DEFAULT_BYTES;
        }

        if ($value > self::MAX_BYTES) {
            return self::MAX_BYTES;
        }

        return $value;
    }

    public static function packagedSizeKey(?int $bytes = null): ?string
    {
        return self::PACKAGED_BYTES[self::byteLength($bytes)] ?? null;
    }

    public static function sizeLabel(?int $bytes = null): string
    {
        $length = self::byteLength($bytes);
        $key = self::PACKAGED_BYTES[$length] ?? null;

        if (is_string($key)) {
            return self::SIZE_LABELS[$key];
        }

        return $length.' bytes';
    }

    public static function packageFileName(?int $bytes = null): ?string
    {
        $key = self::packagedSizeKey($bytes);

        return $key === null ? null : 'speed-probe-'.$key.'.bin';
    }

    public static function packagePath(?int $bytes = null): ?string
    {
        $fileName = self::packageFileName($bytes);

        if ($fileName === null) {
            return null;
        }

        return dirname(__DIR__, 3)
            .DIRECTORY_SEPARATOR.'resources'
            .DIRECTORY_SEPARATOR.'assets'
            .DIRECTORY_SEPARATOR.'connectivity'
            .DIRECTORY_SEPARATOR.$fileName;
    }

    public static function packagePathForKey(string $sizeKey): string
    {
        return dirname(__DIR__, 3)
            .DIRECTORY_SEPARATOR.'resources'
            .DIRECTORY_SEPARATOR.'assets'
            .DIRECTORY_SEPARATOR.'connectivity'
            .DIRECTORY_SEPARATOR.'speed-probe-'.$sizeKey.'.bin';
    }

    public static function assetsDirectory(): string
    {
        return dirname(self::packagePathForKey('1m'));
    }

    public static function headerPrefix(int $bytes): string
    {
        $label = self::sizeLabel($bytes);

        return self::TITLE."\n"
            .'Size: '.$bytes.' bytes ('.$label.")\n"
            .str_repeat('=', 60)."\n\n";
    }

    public static function defaultRoutePath(?int $bytes = null): string
    {
        $key = self::packagedSizeKey($bytes);

        if ($key !== null) {
            return 'developer-support/speed-probe-'.$key.'.bin';
        }

        return 'developer-support/speed-probe.bin';
    }

    /**
     * Site-root-relative public path override (e.g. panel/speed-probe-1m.bin → /panel/...).
     */
    public static function publicRelativePath(): ?string
    {
        $configured = config('filament-project-passport.connectivity.speed_probe_public_path');

        if ($configured === null || $configured === '') {
            $configured = config('filament-project-passport.connectivity.speed_probe_path');
        }

        if (! is_string($configured) || trim($configured) === '') {
            return null;
        }

        return self::sanitizeRelativePath($configured);
    }

    public static function routeName(?string $panelId = null): string
    {
        $panelId ??= self::currentPanelId();

        return 'filament.'.$panelId.'.connectivity.speed-probe';
    }

    /**
     * URL priority:
     * 1) speed_probe_url (CDN / absolute / root-relative)
     * 2) speed_probe_public_path (site public URL, e.g. /panel/speed-probe-1m.bin)
     * 3) packaged Filament panel route
     */
    public static function url(?int $bytes = null, ?string $panelId = null): ?string
    {
        $override = config('filament-project-passport.connectivity.speed_probe_url');

        if (is_string($override) && trim($override) !== '') {
            return trim($override);
        }

        $publicPath = self::publicRelativePath();

        if ($publicPath !== null) {
            return '/'.$publicPath;
        }

        $bytes = self::byteLength($bytes);
        $panelId ??= self::currentPanelId();
        $name = self::routeName($panelId);
        $sizeKey = self::packagedSizeKey($bytes);

        if (Route::has($name)) {
            return route($name, [
                'size' => $sizeKey ?? 'custom',
            ], absolute: false);
        }

        $panelPath = self::currentPanelPathPrefix($panelId);

        return rtrim($panelPath, '/').'/'.self::defaultRoutePath($bytes);
    }

    public static function isReady(?int $bytes = null): bool
    {
        $bytes = self::byteLength($bytes);
        $path = self::packagePath($bytes);

        if ($path === null) {
            // Custom sizes are streamed by the panel controller — no packaged file required.
            return true;
        }

        if (! is_file($path) || filesize($path) !== $bytes) {
            return false;
        }

        return ! self::needsRegeneration($path, $bytes);
    }

    /**
     * Regenerate both packaged probe binaries under resources/assets/connectivity.
     */
    public static function ensureExists(): void
    {
        File::ensureDirectoryExists(self::assetsDirectory());

        foreach (self::PACKAGED_BYTES as $byteLength => $sizeKey) {
            self::writePackageFile($sizeKey, $byteLength);
        }
    }

    public static function writePackageFile(string $sizeKey, ?int $byteLength = null): void
    {
        $byteLength ??= match ($sizeKey) {
            '512k' => 524288,
            '1m' => 1048576,
            default => self::DEFAULT_BYTES,
        };

        $path = self::packagePathForKey($sizeKey);

        if (is_file($path) && ! self::needsRegeneration($path, $byteLength)) {
            return;
        }

        if (is_file($path)) {
            unlink($path);
        }

        File::ensureDirectoryExists(dirname($path));

        $handle = fopen($path, 'wb');

        if ($handle === false) {
            return;
        }

        $header = self::headerPrefix($byteLength);
        fwrite($handle, $header);

        $remaining = $byteLength - strlen($header);

        while ($remaining > 0) {
            $writeLength = min($remaining, 65536);
            fwrite($handle, random_bytes($writeLength));
            $remaining -= $writeLength;
        }

        fclose($handle);
    }

    /**
     * @return non-falsy-string|null
     */
    protected static function sanitizeRelativePath(string $path): ?string
    {
        $path = str_replace('\\', '/', trim($path));
        $path = trim($path, '/');

        if ($path === '' || str_starts_with($path, '/') || preg_match('#^[a-zA-Z]:#', $path) === 1) {
            return null;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        return $path;
    }

    protected static function needsRegeneration(string $path, int $expectedLength): bool
    {
        if (filesize($path) !== $expectedLength) {
            return true;
        }

        $header = self::headerPrefix($expectedLength);
        $headerLength = strlen($header);

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return true;
        }

        $prefix = fread($handle, $headerLength) ?: '';
        $payloadSample = fread($handle, 1024) ?: '';
        fclose($handle);

        if ($prefix !== $header) {
            return true;
        }

        return $payloadSample === str_repeat("\0", strlen($payloadSample));
    }

    protected static function currentPanelId(): string
    {
        if (! class_exists(Filament::class) || ! app()->bound('filament')) {
            return 'admin';
        }

        try {
            return Filament::getCurrentPanel()?->getId() ?? 'admin';
        } catch (Throwable) {
            return 'admin';
        }
    }

    protected static function currentPanelPathPrefix(?string $panelId = null): string
    {
        $fallback = '/admin/';

        if (! class_exists(Filament::class) || ! app()->bound('filament')) {
            return $fallback;
        }

        try {
            $panel = $panelId !== null
                ? Filament::getPanel($panelId)
                : Filament::getCurrentPanel();

            return '/'.trim((string) ($panel?->getPath() ?? 'admin'), '/').'/';
        } catch (Throwable) {
            return $fallback;
        }
    }
}
