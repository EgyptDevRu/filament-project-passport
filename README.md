# Filament Project Passport

[![Latest Version on Packagist](https://img.shields.io/packagist/v/egyptdevru/filament-project-passport.svg?style=flat-square)](https://packagist.org/packages/egyptdevru/filament-project-passport)
[![Total Downloads](https://img.shields.io/packagist/dt/egyptdevru/filament-project-passport.svg?style=flat-square)](https://packagist.org/packages/egyptdevru/filament-project-passport)

Built for **existing EgyptDev Studio customers**.

Support status, documentation, and other studio-backed features only work when this install has an **active EgyptDev Studio contract**. You can still install the package without one, but those features stay locked.

## Features

- Auto-registers a **Developer Support** navigation group (Status + Documentation) on every Filament panel — no `PanelProvider` edits required
- Support Status page for EgyptDev development / maintenance / support coverage
- Recursive `.docs/**/*.md` viewer with sidebar navigation, Mermaid diagrams, and in-viewer Markdown links
- Configurable navigation label/icon/sort/group and authorization rules
- License Audit for Composer package commercial-license compatibility
- Dependency Audit for outdated packages, security advisories, Laravel & Filament
- Open Source Licenses page (linked from Support Status) with full LICENSE texts per package
- **Connectivity** topbar chip: heartbeat availability, speed probe (~Mbps Good/Bad), offline state, and “Back online” banner (does **not** register a service worker, webmanifest, or offline page)

## Requirements

- PHP 8.3+
- Laravel 11 / 12 / 13+
- Filament `^3.0` | `^4.0` | `^5.0`

## Installation

```bash
composer require egyptdevru/filament-project-passport:"*"
```

This installs with a `*` version constraint so Composer always resolves the latest release on update.

Publish the config (UI + authorization only):

```bash
php artisan vendor:publish --tag="filament-project-passport-config"
```

Optionally publish views:

```bash
php artisan vendor:publish --tag="filament-project-passport-views"
```

After install, open any Filament panel — the **Developer Support** group appears at the end of the navigation with **Status**, **Documentation**, **License Audit**, and **Dependency Audit**.

Artisan commands and their schedule entries are registered by the package automatically. You do **not** need to add them to your app’s `routes/console.php` / `Kernel` schedule. You only need Laravel’s normal scheduler cron on the server (see below).

## Configuration

### Per-environment overrides via `.env`

The most commonly environment-specific settings can be overridden with `.env` variables instead of editing the published config file, so a local-only tweak (e.g. previewing docs on your machine) never gets committed and rolled out to staging/production by accident:

| `.env` variable                                        | Config key                              | Default |
|--------------------------------------------------------|-----------------------------------------|---------|
| `FILAMENT_PROJECT_PASSPORT_RESTRICTED_TO_ADMINS`       | `authorization.restricted_to_admins`    | `true`  |
| `FILAMENT_PROJECT_PASSPORT_RESTRICT_NON_PRODUCTION`    | `authorization.restrict_non_production` | `true`  |
| `FILAMENT_PROJECT_PASSPORT_DOCS_ENABLED`               | `docs.enabled`                          | `true`  |
| `FILAMENT_PROJECT_PASSPORT_DOCS_ALLOW_NON_PRODUCTION`  | `docs.allow_non_production`             | `false` |
| `FILAMENT_PROJECT_PASSPORT_DEPENDENCY_AUDIT_USE_QUEUE` | `dependency_audit.use_queue`            | `true`  |
| `FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_ENABLED` | `connectivity.enabled` | `true` |
| `FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_HEARTBEAT_INTERVAL` | `connectivity.heartbeat_interval_seconds` | `15` |
| `FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_HEARTBEAT_TIMEOUT` | `connectivity.heartbeat_timeout_ms` | `4000` |
| `FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_HEARTBEAT_FAILURES` | `connectivity.heartbeat_failures_before_offline` | `1` |
| `FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_GOOD_MBPS` | `connectivity.heartbeat_good_mbps_threshold` | `1` |
| `FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_SPEED_PROBE_ENABLED` | `connectivity.speed_probe_enabled` | `true` |
| `FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_SPEED_PROBE_BYTES` | `connectivity.speed_probe_bytes` | `1048576` (1 MiB; also `524288` = 512 KiB packaged; other sizes stream) |
| `FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_SPEED_PROBE_INTERVAL` | `connectivity.speed_probe_interval_seconds` | `120` |
| `FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_SPEED_PROBE_TIMEOUT` | `connectivity.speed_probe_timeout_ms` | `60000` |
| `FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_SPEED_PROBE_RESUME_DELAY` | `connectivity.speed_probe_resume_delay_ms` | `2500` |
| `FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_SPEED_PROBE_PATH` | `connectivity.speed_probe_public_path` | _(empty — e.g. `panel/speed-probe-1m.bin` → `/panel/...`)_ |
| `FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_SPEED_PROBE_URL` | `connectivity.speed_probe_url` | _(empty — wins over path when set)_ |

Connectivity also uses `connectivity.heartbeat_backoff_seconds` (default `[15, 30, 60]`, config-only).

Optional **path behaviours** (config-only, empty by default) map panel URL segments to reconnect UX:

| Config key | Behaviour |
| ---------- | --------- |
| `connectivity.path_behaviours.reload_on_reconnect` | Full page reload when back online (no “Back online” toast) |
| `connectivity.path_behaviours.offline_modal` | Blocking offline modal instead of the status chip |

Example:

```php
'path_behaviours' => [
    'reload_on_reconnect' => ['live-board', 'schedule'],
    'offline_modal' => ['live-board'],
],
```

**Heartbeat ping** (`{panel}/connectivity/ping`) requires an authenticated Filament panel session and is rate-limited per user (60/min; not shared by office CGNAT IP). Do not edge-cache the ping URL.

Speed probes ship inside the package (`speed-probe-512k.bin` = 524288 bytes, `speed-probe-1m.bin` = 1048576 bytes). **URL priority:** `speed_probe_url` → `speed_probe_public_path` (e.g. `panel/speed-probe-1m.bin`) → default panel route `{panel}/developer-support/speed-probe-{512k|1m|custom}.bin`. Custom `speed_probe_bytes` values are streamed (no host `public/` write). Packaged probe responses are public and edge-cacheable (`Cache-Control: public, max-age=86400, immutable`); the browser still uses `fetch` `cache: 'no-store'` for measurement. The probe route is public and rate-limited per user/session (12/min; falls back to IP only when anonymous).

**Edge Cache Rule (Cloudflare or similar):**

- Default: cache `{panel}/developer-support/speed-probe-512k.bin` and `…/speed-probe-1m.bin` (or `*/developer-support/speed-probe-*.bin`, excluding `-custom`).
- Custom: if `speed_probe_url` or `speed_probe_public_path` is set, point the Cache Rule at **that** hostname/path instead (host must serve a stable file with cacheable headers).
- Do not cache `…/speed-probe-custom.bin` or the ping URL.

Maintainers can regenerate packaged binaries with:

```bash
php artisan filament-project-passport:ensure-speed-probe
```

Host apps can listen for `fi-pp-connectivity:offline` / `fi-pp-connectivity:online` (and the compatibility alias `pwa-back-online`) on `window`. Detect a Passport build that includes connectivity with `EgyptDevRu\FilamentProjectPassport\Support\Connectivity\Connectivity::isAvailable()`.

`fi-pp-connectivity-status--offline` is a stable public marker class. Passport applies it to the connectivity status chip when the panel is offline. Host applications may query it (for example `document.querySelector('.fi-pp-connectivity-status--offline')`) to detect Passport’s offline state. The class name will not be changed in compatible releases. Appearance (colors, layout, and other CSS) is not part of that contract. Other connectivity chip classes are internal unless they are listed here as stable markers.

For example, to preview documentation content locally without touching the committed config:

```env
# .env (local only, not committed)
FILAMENT_PROJECT_PASSPORT_DOCS_ALLOW_NON_PRODUCTION=true
```

If you run `php artisan config:cache`, re-run it after changing any of these `.env` values.

### Authorization evaluation order

1. If `gate_name` is set and defined, that Gate decides access
2. Spatie / Shield permission:
   - If `permission` is set, that key is checked via `can()` / `hasPermissionTo()`
   - If `permission` is `null` and **Filament Shield** is installed, one custom permission `View:DeveloperSupport` (label `[Package] Developer Support`) is registered and checked **only after** it exists in Spatie's store (typically after `php artisan shield:generate`). The four Developer Support pages are excluded from Shield page discovery so they do not invent unused `View:StatusPage`-style keys.
   - If Shield is not installed, or the permission has not been generated yet, this step is skipped
3. If `allowed_emails` is non-empty, only those emails may access
4. If `restricted_to_admins` **or** `restrict_non_production` is `true` (both default `true`), only admin-like users (flags / roles) may access — in every environment
5. Otherwise (both `false`), any authenticated Filament user may access

Override the Shield key or UI label in the published config (`authorization.permission` / `authorization.permission_label`). After changing them, re-run `php artisan shield:generate` so the Role Resource stays in sync.

## Local documentation

Place Markdown files in your application root:

```text
.docs/
  getting-started.md
  deployment/
    checklist.md
```

They appear in a sidebar on the **Documentation** page. Documentation is shown only when EgyptDev support status allows it.

## Scheduled audits

These commands are auto-registered with the package:

```bash
# Refresh Composer dependency audit (skips when cache is less than 7 days; Sundays always refresh)
php artisan filament-project-passport:refresh-dependency-audit

# Force dependency audit refresh
php artisan filament-project-passport:refresh-dependency-audit --force

# Refresh Composer license audit (skips when cache is younger than 14 days)
php artisan filament-project-passport:refresh-license-audit

# Force license audit refresh
php artisan filament-project-passport:refresh-license-audit --force

# Refresh open source license texts (skips when cache is younger than 14 days)
php artisan filament-project-passport:refresh-open-source-licenses

# Force open source licenses refresh
php artisan filament-project-passport:refresh-open-source-licenses --force
```

The package also schedules them automatically (app timezone):

| Job                                                       | When                                                                                                    |
|-----------------------------------------------------------|---------------------------------------------------------------------------------------------------------|
| `filament-project-passport:refresh-dependency-audit`      | Every day at `03:00` (Sunday always refreshes; other days only if the cache is missing or ≥ 7 days old) |
| `filament-project-passport:refresh-license-audit`         | Every day at `03:00` (runs a refresh only if the cache is missing or ≥ 14 days old)                     |
| `filament-project-passport:refresh-open-source-licenses`  | Every day at `03:00` (runs a refresh only if the cache is missing or ≥ 14 days old)                     |

Dependency Audit invokes Composer via project `composer.phar` (if present) or the global `composer` binary. Place a `composer.phar` in the application root when the server has no global Composer.

Ensure the host application runs Laravel’s scheduler, for example:

```cron
* * * * * cd /path-to-your-project && php artisan schedule:run >> /dev/null 2>&1
```

## Testing

```bash
composer test
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Credits

- [Roman Chutchev](https://github.com/RChutchev)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
