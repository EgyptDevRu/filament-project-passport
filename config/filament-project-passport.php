<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Navigation
    |--------------------------------------------------------------------------
    |
    | Pages are registered under a dedicated group at the end of the menu.
    | group_sort is added to each page sort so the whole group stays last.
    |
    */

    'navigation' => [

        'group' => 'Developer Support',

        'group_sort' => 9990,

        'pages' => [

            'status' => [
                'label' => 'Status',
                'icon' => 'heroicon-o-shield-check',
                'sort' => 1,
            ],

            'documentation' => [
                'label' => 'Documentation',
                'icon' => 'heroicon-o-book-open',
                'sort' => 2,
            ],

            'license_audit' => [
                'label' => 'License Audit',
                'icon' => 'heroicon-o-scale',
                'sort' => 3,
            ],

            'security_audit' => [
                'label' => 'Security Audit',
                'icon' => 'heroicon-o-lock-closed',
                'sort' => 4,
            ],

            'dependency_audit' => [
                'label' => 'Dependency Audit',
                'icon' => 'heroicon-o-cube',
                'sort' => 5,
            ],

            /*
             * Hidden from the navigation menu; linked from Support Status →
             * About this support status.
             */
            'open_source_licenses' => [
                'label' => 'Open Source Licenses',
                'icon' => 'heroicon-o-document-text',
                'sort' => 6,
            ],

        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Authorization
    |--------------------------------------------------------------------------
    |
    | Control who can access the Developer Support pages.
    |
    | These pages expose sensitive operational data (installed package
    | versions, outdated packages, and known security advisories from
    | `composer audit`). That is effectively a vulnerability map for this
    | specific installation, so access is admin-only by default.
    |
    | Evaluation order:
    | 1. If `gate_name` is set and the gate is defined, that gate decides access.
    | 2. Spatie / Shield permission (see `permission` below).
    | 3. If `allowed_emails` is a non-empty array, only those emails may access.
    | 4. If `restricted_to_admins` OR `restrict_non_production` is true (both
    |    default true), only admin / super-admin style users may access —
    |    in every environment (production and non-production).
    | 5. Otherwise (both false), any authenticated Filament user may access.
    |
    */

    'authorization' => [

        /*
         * Default true. When true, only admin / super-admin style users can
         * open the Security Audit, Dependency Audit, License Audit, and
         * Status pages — in every environment.
         *
         * Combined with `restrict_non_production` via OR: either flag being
         * true keeps the pages admin-only. Set both to false only if every
         * authenticated panel user should be trusted with that information
         * — not recommended.
         *
         * Override per environment via .env (not committed):
         * FILAMENT_PROJECT_PASSPORT_RESTRICTED_TO_ADMINS=false
         */
        'restricted_to_admins' => env('FILAMENT_PROJECT_PASSPORT_RESTRICTED_TO_ADMINS', true),

        /*
         * Default true. Same admin-only effect as `restricted_to_admins`,
         * also in every environment. Kept as a separate switch so hosts can
         * flip one without the other; OR means one true flag is enough to
         * lock non-admins out.
         *
         * To allow non-admin access everywhere, set both this and
         * `restricted_to_admins` to false.
         *
         * Override per environment via .env (not committed):
         * FILAMENT_PROJECT_PASSPORT_RESTRICT_NON_PRODUCTION=false
         */
        'restrict_non_production' => env('FILAMENT_PROJECT_PASSPORT_RESTRICT_NON_PRODUCTION', true),

        /*
         * Optional allow-list of email addresses. When non-empty, only users
         * whose email is in this list may access the pages.
         *
         * @var list<string>
         */
        'allowed_emails' => [
            // 'admin@example.com',
        ],

        /*
         * Optional Laravel Gate name. When set and the gate exists, it takes
         * precedence over allowed_emails / admin restrictions.
         *
         * Example: Gate::define('view-developer-wizard', fn ($user) => ...);
         */
        'gate_name' => null,

        /*
         * Optional Spatie / Shield permission name.
         *
         * Null (default): when bezhansalleh/filament-shield is installed, this
         * package registers one custom permission (`View:DeveloperSupport`,
         * label below) and excludes the four Developer Support pages from
         * Shield page discovery. That key is enforced only after it exists in
         * Spatie's permission store (after `shield:generate`). Until then —
         * and on installs without Shield — evaluation falls through to
         * allowed_emails / restricted_to_admins.
         *
         * Set a non-empty string to always check that permission via
         * `can()` / `hasPermissionTo()` (and to register that key with Shield
         * instead of the default).
         */
        'permission' => null,

        /*
         * Label shown in Shield's Role Resource Custom Permissions tab.
         */
        'permission_label' => '[Package] Developer Support',

        /*
         * Extra role names accepted by the built-in "admin-like" heuristic
         * used when `restricted_to_admins` or `restrict_non_production` is
         * true (checked via `hasRole()`). Defaults already covered:
         * super_admin, super-admin, admin, Administrator — filament-shield's
         * default super-admin role name is included automatically. Add custom
         * names for legacy or multi-guard installs with a differently named
         * admin role.
         *
         * @var list<string>
         */
        'admin_roles' => [
            // 'staff',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Documentation
    |--------------------------------------------------------------------------
    |
    | Local Markdown documentation is loaded from a `.docs` directory in the
    | root of the consuming Laravel application (base_path('.docs')).
    |
    | The Documentation page is only available when the license check returns
    | an official copy for the current domain.
    |
    | By default, documentation content is shown in production only so
    | non-production installs cannot browse or copy shipped docs. The menu
    | item still appears when the license allows it; only the page body is
    | replaced with a placeholder. Set allow_non_production to true to
    | override (e.g. local preview while building docs).
    |
    */

    'docs' => [

        'directory' => '.docs',

        /*
         * Override per environment via .env (not committed):
         * FILAMENT_PROJECT_PASSPORT_DOCS_ENABLED=false
         */
        'enabled' => env('FILAMENT_PROJECT_PASSPORT_DOCS_ENABLED', true),

        /*
         * When false (default), documentation content is hidden outside
         * APP_ENV=production. Set true to allow content in local/staging.
         *
         * Override per environment via .env (not committed):
         * FILAMENT_PROJECT_PASSPORT_DOCS_ALLOW_NON_PRODUCTION=true
         */
        'allow_non_production' => env('FILAMENT_PROJECT_PASSPORT_DOCS_ALLOW_NON_PRODUCTION', false),

        /*
         * Mermaid diagram renderer, loaded from a CDN with Subresource
         * Integrity so the fetched file cannot be tampered with in transit.
         * `integrity` must always match the exact file published under
         * `version` — bumping one without the other breaks diagram
         * rendering (the browser refuses to run a script that fails its
         * integrity check). Regenerate via:
         * `curl -s https://cdn.jsdelivr.net/npm/mermaid@<version>/dist/mermaid.min.js | openssl dgst -sha384 -binary | openssl base64 -A`
         */
        'mermaid' => [
            'version' => '11.16.0',
            'integrity' => 'sha384-T/0lMUdJpd2S1ZHtRiofG3htU3xPCrFVeAQ1UUE2TJwlEJSV5NUwn30kP28n238E',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Dependency audit
    |--------------------------------------------------------------------------
    |
    | Cold scans run Composer outdated/audit outside the Livewire request
    | (queue worker when available, otherwise a detached artisan process).
    | The page only reads cache and polls — same idea as Filament deferLoading.
    |
    */

    'dependency_audit' => [

        /*
         * When true and queue.default is not "sync", dispatch RefreshDependencyAuditJob.
         * Requires `php artisan queue:work` (or Horizon) in the host app.
         *
         * Override per environment via .env (not committed):
         * FILAMENT_PROJECT_PASSPORT_DEPENDENCY_AUDIT_USE_QUEUE=false
         */
        'use_queue' => env('FILAMENT_PROJECT_PASSPORT_DEPENDENCY_AUDIT_USE_QUEUE', true),

        /*
         * Optional absolute npm binary override. When unset, Passport probes common
         * installs automatically (official Linux node-v under /usr/local/lib/nodejs,
         * nvm, fnm, /usr/local/bin/npm, Windows Program Files nodejs, FlyEnv, etc.).
         *
         * FILAMENT_PROJECT_PASSPORT_NPM_BINARY=/usr/local/lib/nodejs/node-v24.6.0/bin/npm
         */
        'npm_binary' => env('FILAMENT_PROJECT_PASSPORT_NPM_BINARY'),

    ],

    /*
    |--------------------------------------------------------------------------
    | Connectivity (network quality chip)
    |--------------------------------------------------------------------------
    |
    | Topbar heartbeat + speed probe for every Filament panel. Does not
    | register a service worker, webmanifest, or offline page — host apps
    | that need PWA caching keep those locally and may gate on this feature.
    |
    */

    'connectivity' => [

        /*
         * Override per environment via .env:
         * FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_ENABLED=false
         */
        'enabled' => (bool) env('FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_ENABLED', true),

        'heartbeat_interval_seconds' => (int) env('FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_HEARTBEAT_INTERVAL', 15),

        'heartbeat_timeout_ms' => (int) env('FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_HEARTBEAT_TIMEOUT', 4000),

        'heartbeat_failures_before_offline' => (int) env('FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_HEARTBEAT_FAILURES', 1),

        /*
         * Throughput at or above this (Mbps) shows "Good"; below shows "Bad" while online.
         */
        'heartbeat_good_mbps_threshold' => (float) env('FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_GOOD_MBPS', 1),

        /*
         * Exponential backoff (seconds) when the server is unreachable.
         *
         * @var list<int>
         */
        'heartbeat_backoff_seconds' => [15, 30, 60],

        /*
         * Packaged speed-probe binaries (ASCII header + random payload):
         *   resources/assets/connectivity/speed-probe-512k.bin  → 524288 bytes (512 KiB)
         *   resources/assets/connectivity/speed-probe-1m.bin    → 1048576 bytes (1 MiB)
         *
         * Header starts with:
         *   Filament Project Passport Speed Probe File
         *   Size: {N} bytes (...)
         *
         * speed_probe_bytes: expected download size (default 1048576).
         *   Use 524288 or 1048576 to hit a packaged file; any other value in
         *   4096..16777216 is streamed by the panel route (no host public/ write).
         *
         * URL resolution priority (first set wins):
         *   1) speed_probe_url — absolute or root-relative CDN/static URL
         *   2) speed_probe_public_path — site public path, e.g. panel/speed-probe-1m.bin
         *      → served as /panel/speed-probe-1m.bin (host must provide the file)
         *   3) default panel route {panel}/developer-support/speed-probe-{512k|1m|custom}.bin
         *
         * Edge cache (Cloudflare Cache Rule, etc.):
         *   - Cache the default packaged URIs:
         *       {panel}/developer-support/speed-probe-512k.bin
         *       {panel}/developer-support/speed-probe-1m.bin
         *     (or one rule matching .../developer-support/speed-probe-512k|1m.bin)
         *   - If speed_probe_url or speed_probe_public_path is set, cache THAT URI instead.
         *   - Do not cache connectivity/ping or …/speed-probe-custom.bin (no-store).
         *   Packaged responses send Cache-Control: public, max-age=86400, immutable.
         */
        'speed_probe_enabled' => (bool) env('FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_SPEED_PROBE_ENABLED', true),

        'speed_probe_bytes' => (int) env('FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_SPEED_PROBE_BYTES', 1048576),

        'speed_probe_interval_seconds' => (int) env('FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_SPEED_PROBE_INTERVAL', 120),

        'speed_probe_timeout_ms' => (int) env('FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_SPEED_PROBE_TIMEOUT', 60000),

        'speed_probe_resume_delay_ms' => (int) env('FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_SPEED_PROBE_RESUME_DELAY', 2500),

        'speed_probe_public_path' => env('FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_SPEED_PROBE_PATH'),

        'speed_probe_url' => env('FILAMENT_PROJECT_PASSPORT_CONNECTIVITY_SPEED_PROBE_URL'),

        /*
         * Optional panel URL segments that opt into reconnect behaviours.
         * Leave empty to use the default chip + “Back online” banner everywhere.
         *
         * - reload_on_reconnect: full page reload when back online (no toast)
         * - offline_modal: blocking offline modal instead of the status chip
         *   (list the same segment under reload_on_reconnect when both are needed)
         */
        'path_behaviours' => [

            /*
             * @var list<string>
             */
            'reload_on_reconnect' => [],

            /*
             * @var list<string>
             */
            'offline_modal' => [],

        ],

    ],

];
