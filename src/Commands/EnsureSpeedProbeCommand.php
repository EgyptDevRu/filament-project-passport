<?php

namespace EgyptDevRu\FilamentProjectPassport\Commands;

use EgyptDevRu\FilamentProjectPassport\Support\Connectivity\SpeedProbe;
use Illuminate\Console\Command;

class EnsureSpeedProbeCommand extends Command
{
    protected $signature = 'filament-project-passport:ensure-speed-probe';

    protected $description = 'Generate or refresh packaged connectivity speed-probe binaries under resources/assets/connectivity';

    public function handle(): int
    {
        SpeedProbe::ensureExists();

        foreach (SpeedProbe::PACKAGED_BYTES as $bytes => $sizeKey) {
            $this->info(sprintf(
                'Speed probe ready: %s (%d bytes) → %s',
                $sizeKey,
                $bytes,
                SpeedProbe::packagePathForKey($sizeKey),
            ));
        }

        return self::SUCCESS;
    }
}
