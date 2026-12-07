# Changelog

All notable changes to `filament-project-passport` will be documented in this file.

## v1.1.0 - 2026-12-07

Adds a Filament top-bar indicator that watches whether the panel is reachable and how strong the connection feels while you work.

- Live heartbeat - periodically checks that the server is answering, so the chip can show online/offline without a full page reload.
- Speed check - occasionally downloads a small packaged probe file to estimate throughput and label the link as good or poor while you’re still online.
- Reconnect Behavior - optional path rules for pages that should reload or show a blocking offline modal when the connection drops and returns.
- Safer by default - the heartbeat requires a signed-in panel session and is rate-limited per user (shared office IPs don’t block each other); the speed probe can be edge-cached, with docs for Cloudflare rules on the default or a custom URL.

## 1.0.0 - 2026-07-26

- Initial release
- Zero-setup Filament page registration across all panels (Filament v3 / v4 / v5)
- Local `.docs` Markdown documentation viewer
- Configurable navigation and authorization
