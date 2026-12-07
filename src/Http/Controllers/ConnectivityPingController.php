<?php

namespace EgyptDevRu\FilamentProjectPassport\Http\Controllers;

use Illuminate\Http\JsonResponse;

class ConnectivityPingController
{
    public function __invoke(): JsonResponse
    {
        abort_unless((bool) config('filament-project-passport.connectivity.enabled'), 404);

        return response()
            ->json([
                'ok' => true,
                'ts' => now()->getTimestamp(),
                'ts_ms' => (int) round(microtime(true) * 1000),
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate')
            ->header('Pragma', 'no-cache')
            ->header('X-PWA-Heartbeat', 'live');
    }
}
