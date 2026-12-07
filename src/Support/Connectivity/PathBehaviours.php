<?php

namespace EgyptDevRu\FilamentProjectPassport\Support\Connectivity;

/**
 * Panel URL segment lists that change connectivity reconnect UX.
 */
final class PathBehaviours
{
    /**
     * @return list<string>
     */
    public static function reloadOnReconnect(): array
    {
        [$reload] = self::resolved();

        return $reload;
    }

    /**
     * @return list<string>
     */
    public static function offlineModal(): array
    {
        [, $modal] = self::resolved();

        return $modal;
    }

    /**
     * @return array{0: list<string>, 1: list<string>}
     */
    protected static function resolved(): array
    {
        $reload = self::stringList(
            config('filament-project-passport.connectivity.path_behaviours.reload_on_reconnect', []),
        );
        $modal = self::stringList(
            config('filament-project-passport.connectivity.path_behaviours.offline_modal', []),
        );

        if ($reload !== [] || $modal !== []) {
            return [$reload, $modal];
        }

        // Deprecated keys kept for published configs that have not migrated yet.
        $deprecatedModal = self::stringList(
            config('filament-project-passport.connectivity.driver_path_segments', []),
        );
        $deprecatedReloadOnly = self::stringList(
            config('filament-project-passport.connectivity.calendar_path_segments', []),
        );

        return [
            array_values(array_unique([...$deprecatedModal, ...$deprecatedReloadOnly])),
            $deprecatedModal,
        ];
    }

    /**
     * @return list<string>
     */
    protected static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $segments = [];

        foreach ($value as $segment) {
            if (! is_string($segment)) {
                continue;
            }

            $segment = trim($segment);

            if ($segment === '') {
                continue;
            }

            $segments[] = $segment;
        }

        return array_values(array_unique($segments));
    }
}
