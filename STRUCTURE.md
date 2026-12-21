# Repository Structure

> **Document status:** Approved — Peyvast Auth 1.1.1 (2026-12-21).

## Runtime

- `peyvast-auth.php`: plugin metadata, constants, Action Scheduler bootstrap loading, autoloader, lifecycle hooks, and boot entry point.
- `lib/action-scheduler/`: bundled Action Scheduler distribution (4.2.0), loaded through its official bootstrap at plugin load time so the runtime picks the newest registered version among plugins.
- `uninstall.php`: conditional options, transient, scheduled-action, table, metadata, challenge, delivery, identity, and log cleanup.
- `src/Core`: lifecycle, compatibility, and settings.
- `src/Domain`: phone, identity, OTP, authentication policy, and security rules.
- `src/Application`: OTP, password, registration, authentication sessions, and phone migration use cases.
- `src/Infrastructure/Persistence`: custom-table stores (including the encrypted OTP delivery staging store), named database locks, and the identity index.
- `src/Infrastructure/Scheduling`: centralized Action Scheduler ownership (hooks, recurring-job lifecycle, maintenance cleanup, unique scheduling) and the OTP delivery handler (synchronous primary request delivery, async secondary email copy `HOOK_DELIVER_EMAIL_COPY`, plus the legacy queued path for transactions created before 1.0.1).
- `src/Infrastructure/Providers`: WordPress HTML email plus seven bundled SMS adapters (Kavenegar, Melipayamak, Msgway, Sms.ir, IPPanel API-key and username/password, and FarazSMS pattern API); the email adapter preserves complete custom HTML documents and derives wrapper locale/direction from WordPress when a fragment needs a document shell.
- `src/Infrastructure/WordPress`: installer, guest session, privacy, redirects, native WordPress menu logout link (`LogoutMenu`), authentication no-cache/refresh handling, Data Layer `user_id`/event tracking (`DataLayer`), and migration notices.
- `src/Infrastructure/Logging`: redacted operational logging with stable error categories.
- `src/Presentation/Rest`: public/admin REST routes with argument schemas, controllers, nonce/origin permission callbacks, and safe response DTOs.
- `src/Presentation/Frontend`: frontend asset loading, localized authentication configuration, and shared neutral markup helpers (`AuthState::render_remember_field()`).
- `src/Presentation/Admin`: settings (including Authentication stay-signed-in options and Data Layer tracking), logs, migration UI (pause/resume/cancel and live polling), provider configuration (including FarazSMS and email), and user profile phone field.
- `src/Presentation/Privacy`: masked identifier presentation.
- `src/Integrations`: Blocks, Bricks, and WooCommerce adapters. Bricks provides `{peyvast_auth_current_url}` and `{peyvast_auth_logout_url}` dynamic tags, and both Bricks and Blocks expose **Stay signed in** text and styling controls.

## Frontend and editor assets

- `assets/js/auth.js`: browser authentication state machine, API client (including single-request `verify-otp` login completion), OTP input handling, timers, synchronized `remember` state across identifier and password stages, immediate `window.dataLayer` event/user_id sync, DOM-built notices (no raw `innerHTML` for messages), focus management, cache-busted post-authentication redirects, `bfcache` reload handling, and security status.
- `assets/js/admin.js`: settings tabs, save flow, provider testing, logs, and security controls.
- `assets/js/admin-migration.js`: batch migration UI.
- `assets/css/auth.css`: frontend authentication styling.
- `assets/css/admin.css`: settings/log/profile styling.
- `assets/css/blocks-editor.css`: Block editor controls.
- `assets/img`: bundled SVG status/loading icons.
- `blocks/auth`: authentication block metadata and renderer.
- `blocks/back-button`: back-button block metadata and renderer.
- `blocks/editor.js`: Block editor controls and preview configuration.

## Localization

`languages/` contains the POT template, Persian PO/MO catalog, and WordPress JavaScript JSON catalogs. Runtime source strings use `peyvast-auth`; locale assets are the only intended source of Persian text.

## Documentation

- `README.md`: user-facing installation and behavior reference.
- `ARCHITECTURE.md`: component and flow reference, including the scheduling layer.
- `STRUCTURE.md`: this map.
- `document.md`: current technical documentation of the shipped behavior.
- `CONTROLLER_AUDIT.md`: Bricks and Blocks controller types, targets, connection status, and native editor patterns.
- `SECURITY.md`: security policy, design, and private vulnerability reporting guidance.
- `changelog.txt`: version history and distribution release notes.
- `readme.txt`: WordPress.org plugin readme.

## Release contents

Include runtime PHP, JavaScript, CSS, block, image, localization, the bundled `lib/action-scheduler` library, metadata, license, and user/developer documentation files. Exclude local editor settings, generated archives, and temporary workspace data. Verify the ZIP contains a single `peyvast-auth/` plugin directory and that no secrets or local test artifacts are included.
