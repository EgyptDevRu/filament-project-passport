<?php

use EgyptDevRu\FilamentProjectPassport\Http\Controllers\ConnectivityPingController;
use EgyptDevRu\FilamentProjectPassport\Http\Controllers\ConnectivitySpeedProbeController;
use EgyptDevRu\FilamentProjectPassport\Support\Connectivity\Connectivity;
use EgyptDevRu\FilamentProjectPassport\Support\Connectivity\PathBehaviours;
use EgyptDevRu\FilamentProjectPassport\Support\Connectivity\SpeedProbe;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('exposes the connectivity availability API', function () {
    expect(Connectivity::isAvailable())->toBeTrue()
        ->and(Connectivity::isEnabled())->toBeTrue();
});

it('ships packaged speed probe binaries with readable headers', function () {
    foreach (SpeedProbe::PACKAGED_BYTES as $bytes => $size) {
        $path = SpeedProbe::packagePathForKey($size);

        expect(is_file($path))->toBeTrue()
            ->and(filesize($path))->toBe($bytes);

        $header = SpeedProbe::headerPrefix($bytes);
        $prefix = file_get_contents($path, false, null, 0, strlen($header));

        expect($prefix)->toBe($header)
            ->and(str_starts_with($prefix, SpeedProbe::TITLE."\n"))->toBeTrue()
            ->and($prefix)->toContain('Size: '.$bytes.' bytes');
    }
});

it('resolves speed_probe_bytes including custom values', function () {
    config(['filament-project-passport.connectivity.speed_probe_bytes' => 524288]);

    expect(SpeedProbe::byteLength())->toBe(524288)
        ->and(SpeedProbe::packagedSizeKey())->toBe('512k')
        ->and(SpeedProbe::defaultRoutePath())->toBe('developer-support/speed-probe-512k.bin');

    config(['filament-project-passport.connectivity.speed_probe_bytes' => 1048576]);

    expect(SpeedProbe::byteLength())->toBe(1048576)
        ->and(SpeedProbe::packagedSizeKey())->toBe('1m');

    config(['filament-project-passport.connectivity.speed_probe_bytes' => 8192]);

    expect(SpeedProbe::byteLength())->toBe(8192)
        ->and(SpeedProbe::packagedSizeKey())->toBeNull()
        ->and(SpeedProbe::defaultRoutePath())->toBe('developer-support/speed-probe.bin')
        ->and(SpeedProbe::isReady())->toBeTrue();

    config(['filament-project-passport.connectivity.speed_probe_bytes' => 100]);

    expect(SpeedProbe::byteLength())->toBe(SpeedProbe::DEFAULT_BYTES);
});

it('prefers speed_probe_url over public path, and public path over panel route', function () {
    config([
        'filament-project-passport.connectivity.speed_probe_bytes' => 1048576,
        'filament-project-passport.connectivity.speed_probe_url' => 'https://cdn.example.test/probe.bin',
        'filament-project-passport.connectivity.speed_probe_public_path' => 'panel/speed-probe-1m.bin',
    ]);

    expect(SpeedProbe::url())->toBe('https://cdn.example.test/probe.bin');

    config([
        'filament-project-passport.connectivity.speed_probe_url' => null,
        'filament-project-passport.connectivity.speed_probe_public_path' => 'panel/speed-probe-1m.bin',
    ]);

    expect(SpeedProbe::url())->toBe('/panel/speed-probe-1m.bin')
        ->and(SpeedProbe::publicRelativePath())->toBe('panel/speed-probe-1m.bin');

    config([
        'filament-project-passport.connectivity.speed_probe_url' => null,
        'filament-project-passport.connectivity.speed_probe_public_path' => null,
    ]);

    expect(SpeedProbe::url())->toContain('developer-support/speed-probe-1m.bin');
});

it('sanitizes traversal-style speed probe public paths', function () {
    config([
        'filament-project-passport.connectivity.speed_probe_bytes' => 1048576,
        'filament-project-passport.connectivity.speed_probe_public_path' => '../secrets/probe.bin',
        'filament-project-passport.connectivity.speed_probe_url' => null,
    ]);

    expect(SpeedProbe::publicRelativePath())->toBeNull()
        ->and(SpeedProbe::url())->toContain('developer-support/speed-probe-1m.bin');
});

it('returns a live heartbeat payload when connectivity is enabled', function () {
    $controller = app(ConnectivityPingController::class);
    $response = $controller();

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('X-PWA-Heartbeat'))->toBe('live')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->getData(true))->toMatchArray(['ok' => true])
        ->and($response->getData(true))->toHaveKeys(['ts', 'ts_ms']);
});

it('aborts the heartbeat when connectivity is disabled', function () {
    config(['filament-project-passport.connectivity.enabled' => false]);

    $controller = app(ConnectivityPingController::class);

    expect(fn () => $controller())->toThrow(HttpException::class);
});

it('serves the packaged speed probe binary for a valid size', function () {
    config(['filament-project-passport.connectivity.speed_probe_bytes' => 1048576]);

    $controller = app(ConnectivitySpeedProbeController::class);
    $response = $controller('1m');

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Content-Type'))->toStartWith('application/octet-stream')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->getFile()->getSize())->toBe(SpeedProbe::byteLength());

    $stream = $response->getFile()->openFile();
    $header = SpeedProbe::headerPrefix(SpeedProbe::byteLength());
    expect($stream->fread(strlen($header)))->toBe($header);
});

it('streams a custom speed probe size without writing public files', function () {
    config(['filament-project-passport.connectivity.speed_probe_bytes' => 8192]);

    $publicProbe = public_path('panel/custom-probe.bin');

    if (is_file($publicProbe)) {
        unlink($publicProbe);
    }

    $controller = app(ConnectivitySpeedProbeController::class);
    $response = $controller('custom');

    ob_start();
    $response->sendContent();
    $body = ob_get_clean();

    expect($response->getStatusCode())->toBe(200)
        ->and(strlen($body))->toBe(8192)
        ->and(str_starts_with($body, SpeedProbe::TITLE."\n"))->toBeTrue()
        ->and(is_file($publicProbe))->toBeFalse();
});

it('aborts the speed probe when connectivity or the probe is disabled', function () {
    $controller = app(ConnectivitySpeedProbeController::class);

    config(['filament-project-passport.connectivity.enabled' => false]);
    expect(fn () => $controller('1m'))->toThrow(HttpException::class);

    config([
        'filament-project-passport.connectivity.enabled' => true,
        'filament-project-passport.connectivity.speed_probe_enabled' => false,
    ]);
    expect(fn () => $controller('1m'))->toThrow(HttpException::class);
});

it('ships connectivity translations for en, ar, and ru', function () {
    $keys = array_keys(require dirname(__DIR__).'/resources/lang/en/connectivity.php');

    foreach (['en', 'ar', 'ru'] as $locale) {
        $path = dirname(__DIR__)."/resources/lang/{$locale}/connectivity.php";

        expect(is_file($path))->toBeTrue();

        $translations = require $path;

        expect($translations)->toBeArray()
            ->and(array_keys($translations))->toBe($keys)
            ->and(array_filter($translations, static fn ($value) => ! is_string($value) || $value === ''))->toBe([]);
    }
});

it('resolves path behaviours and falls back to deprecated keys when empty', function () {
    config([
        'filament-project-passport.connectivity.path_behaviours' => [
            'reload_on_reconnect' => ['live-board', 'schedule'],
            'offline_modal' => ['live-board'],
        ],
        'filament-project-passport.connectivity.driver_path_segments' => ['ignored-when-new-keys-set'],
        'filament-project-passport.connectivity.calendar_path_segments' => ['also-ignored'],
    ]);

    expect(PathBehaviours::reloadOnReconnect())->toBe(['live-board', 'schedule'])
        ->and(PathBehaviours::offlineModal())->toBe(['live-board']);

    config([
        'filament-project-passport.connectivity.path_behaviours' => [
            'reload_on_reconnect' => [],
            'offline_modal' => [],
        ],
        'filament-project-passport.connectivity.driver_path_segments' => ['field-board'],
        'filament-project-passport.connectivity.calendar_path_segments' => ['availability'],
    ]);

    expect(PathBehaviours::reloadOnReconnect())->toBe(['field-board', 'availability'])
        ->and(PathBehaviours::offlineModal())->toBe(['field-board']);
});

it('renders connectivity script config without writing under public/', function () {
    $publicProbe = public_path('panel/test-speed-probe.bin');

    if (is_file($publicProbe)) {
        unlink($publicProbe);
    }

    config([
        'filament-project-passport.connectivity.enabled' => true,
        'filament-project-passport.connectivity.speed_probe_enabled' => true,
        'filament-project-passport.connectivity.speed_probe_bytes' => 524288,
        'filament-project-passport.connectivity.speed_probe_url' => null,
        'filament-project-passport.connectivity.speed_probe_public_path' => null,
        'filament-project-passport.connectivity.path_behaviours' => [
            'reload_on_reconnect' => ['schedule'],
            'offline_modal' => ['live-board'],
        ],
    ]);

    $html = view('filament-project-passport::components.connectivity.scripts')->render();

    expect($html)->toContain('__fiPpConnectivity')
        ->and($html)->toContain('pingUrl')
        ->and($html)->toContain('speedProbeEnabled: true')
        ->and($html)->toContain('speed-probe-512k.bin')
        ->and($html)->toContain('speedProbeBytes: 524288')
        ->and($html)->toContain('reloadOnReconnectPathSegments')
        ->and($html)->toContain('offlineModalPathSegments')
        ->and($html)->toContain('data-filament-project-passport-connectivity')
        ->and(is_file($publicProbe))->toBeFalse();
});

it('renders a disabled speed probe when config disables it', function () {
    config([
        'filament-project-passport.connectivity.enabled' => true,
        'filament-project-passport.connectivity.speed_probe_enabled' => false,
        'filament-project-passport.connectivity.path_behaviours' => [
            'reload_on_reconnect' => ['schedule'],
            'offline_modal' => ['live-board'],
        ],
    ]);

    $html = view('filament-project-passport::components.connectivity.scripts')->render();

    expect($html)->toContain('speedProbeEnabled: false')
        ->and($html)->toContain('speedProbeUrl: null');
});

it('uses speed_probe_url override in the connectivity script config', function () {
    config([
        'filament-project-passport.connectivity.enabled' => true,
        'filament-project-passport.connectivity.speed_probe_enabled' => true,
        'filament-project-passport.connectivity.speed_probe_bytes' => 1048576,
        'filament-project-passport.connectivity.speed_probe_public_path' => 'panel/speed-probe-1m.bin',
        'filament-project-passport.connectivity.speed_probe_url' => 'https://cdn.example.test/probe.bin',
    ]);

    $html = view('filament-project-passport::components.connectivity.scripts')->render();

    expect($html)->toContain("speedProbeUrl: 'https:\\/\\/cdn.example.test\\/probe.bin'")
        ->and($html)->toContain('speedProbeBytes: 1048576')
        ->and($html)->not->toContain('panel/speed-probe-1m.bin');
});

it('uses speed_probe_public_path when url is not set', function () {
    config([
        'filament-project-passport.connectivity.enabled' => true,
        'filament-project-passport.connectivity.speed_probe_enabled' => true,
        'filament-project-passport.connectivity.speed_probe_bytes' => 1048576,
        'filament-project-passport.connectivity.speed_probe_url' => null,
        'filament-project-passport.connectivity.speed_probe_public_path' => 'panel/speed-probe-1m.bin',
    ]);

    $html = view('filament-project-passport::components.connectivity.scripts')->render();

    expect($html)->toContain("speedProbeUrl: '\\/panel\\/speed-probe-1m.bin'")
        ->and($html)->toContain('speedProbeBytes: 1048576');
});

it('regenerates packaged speed probes via ensureExists', function () {
    $path = SpeedProbe::packagePathForKey('512k');
    $original = file_get_contents($path);
    $bytes = 524288;
    $header = SpeedProbe::headerPrefix($bytes);
    $tampered = $header.str_repeat("\0", $bytes - strlen($header));

    File::put($path, $tampered);

    expect(SpeedProbe::isReady(524288))->toBeFalse();

    try {
        SpeedProbe::writePackageFile('512k', $bytes);

        expect(SpeedProbe::isReady(524288))->toBeTrue()
            ->and(filesize($path))->toBe($bytes)
            ->and(file_get_contents($path))->not->toBe($tampered);
    } finally {
        File::put($path, $original);
    }
});
