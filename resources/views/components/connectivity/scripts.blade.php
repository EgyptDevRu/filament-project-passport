@php
    use EgyptDevRu\FilamentProjectPassport\Support\Connectivity\PathBehaviours;
    use EgyptDevRu\FilamentProjectPassport\Support\Connectivity\SpeedProbe;
    use Filament\Facades\Filament;
    use Illuminate\Support\Facades\Route;

    $panel = null;

    if (class_exists(Filament::class) && app()->bound('filament')) {
        try {
            $panel = Filament::getCurrentPanel();
        } catch (Throwable) {
            $panel = null;
        }
    }

    $panelId = $panel?->getId() ?? 'admin';
    $panelPath = '/'.trim((string) ($panel?->getPath() ?? 'admin'), '/').'/';
    $pingRoute = 'filament.'.$panelId.'.connectivity.ping';
    $pingUrl = Route::has($pingRoute)
        ? route($pingRoute, absolute: false)
        : rtrim($panelPath, '/').'/connectivity/ping';

    $messages = [
        'offlineTitle' => __('filament-project-passport::connectivity.offline_title'),
        'offlineBody' => __('filament-project-passport::connectivity.offline_body'),
        'onlineTitle' => __('filament-project-passport::connectivity.online_title'),
        'onlineBody' => __('filament-project-passport::connectivity.online_body'),
        'updateTitle' => __('filament-project-passport::connectivity.update_title'),
        'updateBody' => __('filament-project-passport::connectivity.update_body'),
        'reload' => __('filament-project-passport::connectivity.reload'),
        'widgetOffline' => __('filament-project-passport::connectivity.widget_offline'),
        'speedChecking' => __('filament-project-passport::connectivity.speed_checking'),
        'speedOnline' => __('filament-project-passport::connectivity.speed_online'),
        'connectionGood' => __('filament-project-passport::connectivity.connection_good'),
        'connectionBad' => __('filament-project-passport::connectivity.connection_bad'),
        'connectionPaused' => __('filament-project-passport::connectivity.connection_paused'),
        'lastTestNever' => __('filament-project-passport::connectivity.last_test_never'),
        'lastTestSecondsAgo' => __('filament-project-passport::connectivity.last_test_seconds_ago'),
        'speedMeasuring' => __('filament-project-passport::connectivity.speed_measuring'),
        'speedOffline' => __('filament-project-passport::connectivity.speed_offline'),
        'speedMbps' => __('filament-project-passport::connectivity.speed_mbps'),
        'speedKbps' => __('filament-project-passport::connectivity.speed_kbps'),
        'offlineDriverTitle' => __('filament-project-passport::connectivity.offline_driver_title'),
        'offlineDriverOk' => __('filament-project-passport::connectivity.offline_driver_ok'),
    ];

    $heartbeatBackoffMs = array_map(
        static fn (int $seconds): int => $seconds * 1000,
        config('filament-project-passport.connectivity.heartbeat_backoff_seconds', [15, 30, 60]),
    );

    $scriptPath = dirname((new ReflectionClass(SpeedProbe::class))->getFileName(), 4).DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'dist'.DIRECTORY_SEPARATOR.'connectivity.js';
    $script = is_file($scriptPath) ? file_get_contents($scriptPath) : false;

    $speedProbeEnabled = (bool) config('filament-project-passport.connectivity.speed_probe_enabled', true);
    $speedProbeBytes = SpeedProbe::byteLength();
    $speedProbeUrl = null;

    if ($speedProbeEnabled) {
        // Priority: speed_probe_url > speed_probe_public_path > panel packaged/stream route.
        $overrideUrl = config('filament-project-passport.connectivity.speed_probe_url');

        if (is_string($overrideUrl) && trim($overrideUrl) !== '') {
            $speedProbeUrl = trim($overrideUrl);
        } else {
            $publicPath = SpeedProbe::publicRelativePath();

            if ($publicPath !== null) {
                $speedProbeUrl = '/'.$publicPath;
            } else {
                $speedProbeRoute = SpeedProbe::routeName($panelId);
                $sizeKey = SpeedProbe::packagedSizeKey($speedProbeBytes) ?? 'custom';

                if (Route::has($speedProbeRoute)) {
                    $speedProbeUrl = route($speedProbeRoute, ['size' => $sizeKey], absolute: false);
                } else {
                    $speedProbeUrl = SpeedProbe::url($speedProbeBytes, $panelId);
                }

                if (! SpeedProbe::isReady($speedProbeBytes)) {
                    $speedProbeUrl = null;
                }
            }
        }
    }

    $speedProbeEnabled = $speedProbeEnabled && $speedProbeUrl !== null;
@endphp

{{-- data-navigate-once: Livewire SPA swaps re-inject scripts; connectivity.js uses top-level const. --}}
<script data-navigate-once>
    window.__fiPpConnectivity = {
        pingUrl: @js($pingUrl),
        speedProbeEnabled: @js($speedProbeEnabled),
        speedProbeUrl: @js($speedProbeUrl),
        panelPath: @js($panelPath),
        reloadOnReconnectPathSegments: @js(PathBehaviours::reloadOnReconnect()),
        offlineModalPathSegments: @js(PathBehaviours::offlineModal()),
        heartbeatIntervalMs: @js((int) config('filament-project-passport.connectivity.heartbeat_interval_seconds') * 1000),
        heartbeatBackoffMs: @js($heartbeatBackoffMs),
        heartbeatTimeoutMs: @js((int) config('filament-project-passport.connectivity.heartbeat_timeout_ms')),
        heartbeatFailuresBeforeOffline: @js((int) config('filament-project-passport.connectivity.heartbeat_failures_before_offline')),
        speedProbeBytes: @js($speedProbeBytes),
        speedProbeIntervalMs: @js((int) config('filament-project-passport.connectivity.speed_probe_interval_seconds', 120) * 1000),
        speedProbeTimeoutMs: @js((int) config('filament-project-passport.connectivity.speed_probe_timeout_ms', 60000)),
        speedProbeResumeDelayMs: @js((int) config('filament-project-passport.connectivity.speed_probe_resume_delay_ms', 2500)),
        goodMbpsThreshold: @js((float) config('filament-project-passport.connectivity.heartbeat_good_mbps_threshold', 1)),
        messages: @js($messages),
    };
</script>
@if ($script !== false && $script !== '')
    <script data-navigate-once data-filament-project-passport-connectivity="1">{!! $script !!}</script>
@endif
