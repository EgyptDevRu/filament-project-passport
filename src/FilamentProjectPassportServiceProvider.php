<?php

namespace EgyptDevRu\FilamentProjectPassport;

use EgyptDevRu\FilamentProjectPassport\Commands\EnsureSpeedProbeCommand;
use EgyptDevRu\FilamentProjectPassport\Commands\RefreshDependencyAuditCommand;
use EgyptDevRu\FilamentProjectPassport\Commands\RefreshLicenseAuditCommand;
use EgyptDevRu\FilamentProjectPassport\Commands\RefreshOpenSourceLicensesCommand;
use EgyptDevRu\FilamentProjectPassport\Http\Controllers\ConnectivityPingController;
use EgyptDevRu\FilamentProjectPassport\Http\Controllers\ConnectivitySpeedProbeController;
use EgyptDevRu\FilamentProjectPassport\Support\Connectivity\ConnectivityThrottle;
use EgyptDevRu\FilamentProjectPassport\Support\Connectivity\SpeedProbe;
use EgyptDevRu\FilamentProjectPassport\Pages\DependencyAuditPage;
use EgyptDevRu\FilamentProjectPassport\Pages\DocumentationPage;
use EgyptDevRu\FilamentProjectPassport\Pages\LicenseAuditPage;
use EgyptDevRu\FilamentProjectPassport\Pages\OpenSourceLicensesPage;
use EgyptDevRu\FilamentProjectPassport\Pages\SecurityAuditPage;
use EgyptDevRu\FilamentProjectPassport\Pages\StatusPage;
use EgyptDevRu\FilamentProjectPassport\Services\ComposerDependencyAuditor;
use EgyptDevRu\FilamentProjectPassport\Services\ComposerLicenseAuditor;
use EgyptDevRu\FilamentProjectPassport\Services\ComposerOpenSourceLicensesAuditor;
use EgyptDevRu\FilamentProjectPassport\Services\DocumentationScanner;
use EgyptDevRu\FilamentProjectPassport\Services\LicenseApiClient;
use EgyptDevRu\FilamentProjectPassport\Services\NpmDependencyAuditor;
use EgyptDevRu\FilamentProjectPassport\Services\NpmLicenseAuditor;
use EgyptDevRu\FilamentProjectPassport\Services\NpmOpenSourceLicensesAuditor;
use EgyptDevRu\FilamentProjectPassport\Services\ThirdPartyLicensesWriter;
use EgyptDevRu\FilamentProjectPassport\Support\EnvironmentWarning;
use EgyptDevRu\FilamentProjectPassport\Support\PageAuthorizer;
use EgyptDevRu\FilamentProjectPassport\Support\ShieldIntegration;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Auth\Events\Login;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Throwable;

class FilamentProjectPassportServiceProvider extends PackageServiceProvider
{
    /**
     * @var list<class-string>
     */
    public const array PAGES = [
        StatusPage::class,
        DocumentationPage::class,
        LicenseAuditPage::class,
        SecurityAuditPage::class,
        DependencyAuditPage::class,
        OpenSourceLicensesPage::class,
    ];

    /**
     * @var array<string, true>
     */
    protected static array $connectivityRoutesRegistered = [];

    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-project-passport')
            ->hasConfigFile()
            ->hasViews()
            ->hasTranslations()
            ->hasRoutes('web')
            ->hasCommands([
                EnsureSpeedProbeCommand::class,
                RefreshDependencyAuditCommand::class,
                RefreshLicenseAuditCommand::class,
                RefreshOpenSourceLicensesCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        // PHPUnit refreshes the app between tests without unloading this class;
        // clear so panel routes are re-queued on each boot.
        self::$connectivityRoutesRegistered = [];

        $this->app->singleton(LicenseApiClient::class);
        $this->app->singleton(DocumentationScanner::class);
        $this->app->singleton(ComposerLicenseAuditor::class);
        $this->app->singleton(ComposerOpenSourceLicensesAuditor::class);
        $this->app->singleton(NpmLicenseAuditor::class);
        $this->app->singleton(NpmOpenSourceLicensesAuditor::class);
        $this->app->singleton(ThirdPartyLicensesWriter::class);
        $this->app->singleton(ComposerDependencyAuditor::class);
        $this->app->singleton(NpmDependencyAuditor::class);

        if (class_exists(Panel::class)) {
            Panel::configureUsing(function (Panel $panel): void {
                $panel->pages(self::PAGES);
                $this->registerConnectivityOnPanel($panel);
            });
        }

        if (class_exists(PanelRegistry::class)) {
            $this->app->afterResolving(PanelRegistry::class, function (PanelRegistry $registry): void {
                // PanelRegistry is an internal-ish Filament class whose API
                // has shifted across major versions.
                if (! method_exists($registry, 'all')) {
                    return;
                }

                foreach ($registry->all() as $panel) {
                    $this->ensurePagesRegistered($panel);
                }
            });
        }
    }

    public function packageBooted(): void
    {
        ShieldIntegration::register();
        $this->app->booted(static fn () => ShieldIntegration::register());

        ConnectivityThrottle::register();

        $this->registerStyles();
        $this->registerConnectivityAssets();
        $this->registerEnvironmentBadge();
        $this->registerEnvironmentWarning();
        $this->registerLtrMainContent();
        $this->registerSchedule();

        if (! class_exists(Filament::class) || ! $this->app->bound('filament')) {
            return;
        }

        Filament::serving(function (): void {
            foreach (Filament::getPanels() as $panel) {
                $this->ensurePagesRegistered($panel);
            }

            // Warm license cache in the background on any Filament request so
            // Documentation / Status do not depend on visiting Status first.
            // Never call the API synchronously here (sidebar must stay fast).
            try {
                if (Filament::auth()->check() && PageAuthorizer::canAccess()) {
                    app(LicenseApiClient::class)->dispatchBackgroundFetch();
                }
            } catch (Throwable) {
                // Auth / panel may be unavailable outside an HTTP panel request.
            }
        });
    }

    protected function registerEnvironmentWarning(): void
    {
        Event::listen(Login::class, function (): void {
            EnvironmentWarning::markPendingAfterLogin();
        });

        if (! class_exists(FilamentView::class) || ! class_exists(PanelsRenderHook::class)) {
            return;
        }

        $hook = null;

        if (defined(PanelsRenderHook::class.'::BODY_END')) {
            $hook = PanelsRenderHook::BODY_END;
        } elseif (defined(PanelsRenderHook::class.'::SCRIPTS_AFTER')) {
            $hook = PanelsRenderHook::SCRIPTS_AFTER;
        }

        if ($hook === null) {
            return;
        }

        FilamentView::registerRenderHook(
            $hook,
            fn (): string => view('filament-project-passport::components.environment-warning-modal')->render(),
        );
    }

    /**
     * Passport UI is English-only for now. When the panel is RTL (e.g. Arabic),
     * keep Developer Support pages LTR by setting dir on Filament's main content.
     */
    protected function registerLtrMainContent(): void
    {
        if (! class_exists(FilamentView::class) || ! class_exists(PanelsRenderHook::class)) {
            return;
        }

        $hook = null;

        if (defined(PanelsRenderHook::class.'::BODY_END')) {
            $hook = PanelsRenderHook::BODY_END;
        } elseif (defined(PanelsRenderHook::class.'::SCRIPTS_AFTER')) {
            $hook = PanelsRenderHook::SCRIPTS_AFTER;
        }

        if ($hook === null) {
            return;
        }

        FilamentView::registerRenderHook(
            $hook,
            fn (): string => view('filament-project-passport::components.ltr-main')->render(),
        );
    }

    protected function registerSchedule(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Daily at 03:00: Sunday always refreshes; other days skip when cache is fresh.
            $schedule
                ->command('filament-project-passport:refresh-dependency-audit')
                ->dailyAt('03:00')
                ->name('filament-project-passport-dependency-audit')
                ->withoutOverlapping();

            // Runs daily at 03:00; command skips when the 14-day cache is still fresh.
            $schedule
                ->command('filament-project-passport:refresh-license-audit')
                ->dailyAt('03:00')
                ->name('filament-project-passport-license-audit')
                ->withoutOverlapping();

            $schedule
                ->command('filament-project-passport:refresh-open-source-licenses')
                ->dailyAt('03:00')
                ->name('filament-project-passport-open-source-licenses')
                ->withoutOverlapping();
        });
    }

    protected function registerEnvironmentBadge(): void
    {
        if (! class_exists(FilamentView::class) || ! class_exists(PanelsRenderHook::class)) {
            return;
        }

        $render = fn (): string => view('filament-project-passport::components.environment-badge')->render();

        // Guard each constant individually — class_exists() only proves the
        // class survived, not that every hook name it defines still exists
        // (render hooks have been added/renamed across Filament majors).
        if (defined(PanelsRenderHook::class.'::TOPBAR_LOGO_AFTER')) {
            // Desktop: logo lives in the topbar (fi-topbar-start is lg:flex only).
            FilamentView::registerRenderHook(PanelsRenderHook::TOPBAR_LOGO_AFTER, $render);
        }

        if (defined(PanelsRenderHook::class.'::SIDEBAR_LOGO_AFTER')) {
            // Mobile: logo lives in the sidebar header (fi-sidebar-header is lg:hidden with topbar).
            FilamentView::registerRenderHook(PanelsRenderHook::SIDEBAR_LOGO_AFTER, $render);
        }
    }

    protected function registerStyles(): void
    {
        $stylesheet = dirname(__DIR__).'/resources/dist/filament-project-passport.css';

        if (! is_file($stylesheet)) {
            return;
        }

        /*
         * Inline CSS via render hook — avoids FilamentAsset publish URLs
         * (e.g. /css/egyptdevru/.../filament-project-passport.css) that 404
         * unless `php artisan filament:assets` is run in the host app.
         */
        if (
            class_exists(FilamentView::class)
            && class_exists(PanelsRenderHook::class)
            && defined(PanelsRenderHook::class.'::STYLES_AFTER')
        ) {
            FilamentView::registerRenderHook(
                PanelsRenderHook::STYLES_AFTER,
                function () use ($stylesheet): string {
                    $css = file_get_contents($stylesheet);

                    if ($css === false || $css === '') {
                        return '';
                    }

                    return '<style data-filament-project-passport="1">'.$css.'</style>';
                },
            );
        }
    }

    protected function registerConnectivityOnPanel(Panel $panel): void
    {
        if (! $this->connectivityFeatureAvailable()) {
            return;
        }

        $panelId = $panel->getId();

        if (isset(self::$connectivityRoutesRegistered[$panelId])) {
            return;
        }

        self::$connectivityRoutesRegistered[$panelId] = true;

        // Ping is session-backed (authenticated panel group) and throttled.
        $panel->authenticatedRoutes(function (): void {
            if (! class_exists(ConnectivityPingController::class)) {
                return;
            }

            Route::get('/connectivity/ping', ConnectivityPingController::class)
                ->middleware('throttle:'.ConnectivityThrottle::PING)
                ->name('connectivity.ping');
        });

        // Speed probe stays public so edge caches can HIT packaged binaries.
        $panel->routes(function (): void {
            if (! class_exists(ConnectivitySpeedProbeController::class) || ! class_exists(SpeedProbe::class)) {
                return;
            }

            Route::get('/developer-support/speed-probe-{size}.bin', ConnectivitySpeedProbeController::class)
                ->where('size', '512k|1m|custom')
                ->middleware('throttle:'.ConnectivityThrottle::SPEED_PROBE)
                ->name('connectivity.speed-probe');
        });
    }

    protected function registerConnectivityAssets(): void
    {
        if (! $this->connectivityFeatureAvailable()) {
            return;
        }

        if (! class_exists(FilamentView::class) || ! class_exists(PanelsRenderHook::class)) {
            return;
        }

        $stylesheet = dirname(__DIR__).'/resources/dist/connectivity.css';

        if (
            is_file($stylesheet)
            && defined(PanelsRenderHook::class.'::STYLES_AFTER')
        ) {
            FilamentView::registerRenderHook(
                PanelsRenderHook::STYLES_AFTER,
                function () use ($stylesheet): string {
                    $css = file_get_contents($stylesheet);

                    if ($css === false || $css === '') {
                        return '';
                    }

                    return '<style data-filament-project-passport-connectivity="1">'.$css.'</style>';
                },
            );
        }

        if (defined(PanelsRenderHook::class.'::TOPBAR_START')) {
            FilamentView::registerRenderHook(
                PanelsRenderHook::TOPBAR_START,
                fn (): string => view('filament-project-passport::components.connectivity.mount-desktop')->render(),
            );
        }

        if (defined(PanelsRenderHook::class.'::USER_MENU_BEFORE')) {
            FilamentView::registerRenderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn (): string => view('filament-project-passport::components.connectivity.mount-mobile')->render(),
            );
        } elseif (defined(PanelsRenderHook::class.'::GLOBAL_SEARCH_BEFORE')) {
            FilamentView::registerRenderHook(
                PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                fn (): string => view('filament-project-passport::components.connectivity.mount-mobile')->render(),
            );
        }

        $scriptsHook = null;

        if (defined(PanelsRenderHook::class.'::SCRIPTS_AFTER')) {
            $scriptsHook = PanelsRenderHook::SCRIPTS_AFTER;
        } elseif (defined(PanelsRenderHook::class.'::BODY_END')) {
            $scriptsHook = PanelsRenderHook::BODY_END;
        }

        if ($scriptsHook !== null) {
            FilamentView::registerRenderHook(
                $scriptsHook,
                fn (): string => view('filament-project-passport::components.connectivity.scripts')->render(),
            );
        }
    }

    protected function ensurePagesRegistered(Panel $panel): void
    {
        $pages = $panel->getPages();
        $missing = [];

        foreach (self::PAGES as $page) {
            if (
                in_array($page, $pages, true)
                || array_key_exists($page, $pages)
            ) {
                continue;
            }

            $missing[] = $page;
        }

        if ($missing !== []) {
            $panel->pages($missing);
        }
    }

    /**
     * Connectivity must be both configured and loadable. Host apps may keep
     * published config while temporarily running an older Passport build.
     */
    protected function connectivityFeatureAvailable(): bool
    {
        if (! (bool) config('filament-project-passport.connectivity.enabled', false)) {
            return false;
        }

        return class_exists(ConnectivityPingController::class);
    }
}
