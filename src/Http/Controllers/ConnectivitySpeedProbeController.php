<?php

namespace EgyptDevRu\FilamentProjectPassport\Http\Controllers;

use EgyptDevRu\FilamentProjectPassport\Support\Connectivity\SpeedProbe;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ConnectivitySpeedProbeController
{
    public function __invoke(string $size = 'custom'): BinaryFileResponse|StreamedResponse
    {
        abort_unless((bool) config('filament-project-passport.connectivity.enabled'), 404);
        abort_unless((bool) config('filament-project-passport.connectivity.speed_probe_enabled', true), 404);

        $configuredBytes = SpeedProbe::byteLength();

        if ($size === '512k' || $size === '1m') {
            $packagedBytes = array_search($size, SpeedProbe::PACKAGED_BYTES, true);
            abort_unless(is_int($packagedBytes), 404);

            // Only serve a packaged file when config asks for that preset (or custom route hit directly).
            $bytes = $configuredBytes === $packagedBytes ? $configuredBytes : $packagedBytes;
            $path = SpeedProbe::packagePathForKey($size);

            abort_unless(is_file($path), 404);

            return response()
                ->file($path, [
                    'Content-Type' => 'application/octet-stream',
                    'Content-Length' => (string) filesize($path),
                    'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
                    'Pragma' => 'no-cache',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
        }

        abort_unless($size === 'custom', 404);

        $bytes = $configuredBytes;
        $header = SpeedProbe::headerPrefix($bytes);
        $remaining = $bytes - strlen($header);

        abort_unless($remaining > 0, 404);

        return response()->stream(function () use ($header, $remaining): void {
            echo $header;

            while ($remaining > 0) {
                $chunk = min($remaining, 65536);
                echo random_bytes($chunk);
                $remaining -= $chunk;
            }
        }, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) $bytes,
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
