# document.md — current technical documentation

> **Document status:** Approved — Peyvast Auth 1.1.1 (2026-12-21).

Reference for the behaviour of **Peyvast Auth 1.1.1** as it exists today. It describes the code, not an aspiration. Layer boundaries live in `ARCHITECTURE.md`; file-level layout lives in `STRUCTURE.md`.

## 1. Identity and requirements

| | |
|---|---|
| Plugin | `peyvast-auth`, version `1.1.1` (`peyvast-auth.php` header, `PEYVAST_AUTH_VERSION`, `readme.txt` stable tag, `changelog.txt`) |
| Requirements | WordPress 6.8+, PHP 8.1+ |
| Database | MySQL/MariaDB with InnoDB required in production. `Installer::schema_ready()` verifies the InnoDB engine via `SHOW TABLE STATUS`, so it reports not-ready on non-MySQL engines (Studio's SQLite layer is a local-development convenience) |
| Bundled dependency | Action Scheduler 4.2.0 in `lib/action-scheduler`, loaded through its official bootstrap so the newest registered version wins when WooCommerce or another plugin also bundles it |
| Text domain | `peyvast-auth` (`languages/peyvast-auth.pot`, `-fa_IR.po`, `-fa_IR.mo`) |

## 2. Runtime map

1. `peyvast-auth.php` defines constants (`PEYVAST_AUTH_VERSION`, `PEYVAST_AUTH_FILE`, `PEYVAST_AUTH_DIR`, `PEYVAST_AUTH_OPTION`, and the five table constants), loads the bundled Action Scheduler bootstrap, registers a PSR-4-style autoloader, and registers activation/deactivation hooks.
2. `Core\Plugin::boot()` on `plugins_loaded` wires settings, scheduling, REST routes, admin screens, integrations and the phone-identity index.
3. `Scheduler::boot()` registers hooks and recurring actions (from `action_scheduler_init`; nothing is scheduled before Action Scheduler is initialised).
4. `Installer::activate()` refuses multisite, creates/verifies the five tables, installs settings defaults, creates the identifier HMAC key (`peyvast_auth_identifier_key`), writes schema health and persists the index rebuild state.

## 3. Data model

Five plugin-owned tables (prefix `{wpdb->prefix}`, names from constants):

| Table | Purpose | Notable columns |
|---|---|---|
| `peyvast_auth_otp_challenges` | OTP challenges and verification tokens | `challenge_id` (UUID, unique), `identifier_hash` (HMAC), `user_id`, `purpose`, `channels`, `otp_hash` (HMAC digest, replaced by the token digest on verify), `expires_at`, `resend_available_at`, `attempts`, `verified_at`, `consumed_at`, `processing_at`, `guest_session_hash` |
| `peyvast_auth_otp_deliveries` | Encrypted delivery staging (and the queue for pre-1.0.1 jobs) | `challenge_id` (PK), `payload`/`iv`/`tag` (AES-256-GCM), `attempts`, `updated_at` |
| `peyvast_auth_phone_identity` | Phone identity index | `user_id`, `source` (`primary`/`legacy_meta`), `canonical_hash`, `canonical_phone`, unique `(user_id, source)` |
| `peyvast_auth_logs` | Operational logs | `level`, `channel`, `event`, `provider`, `user_id`, `request_id`, `message`, `context`, `created_at` |
| `peyvast_auth_security_state` | Authoritative rate-limit/block state | `bucket_key` (PK, HMAC), `algo` (token bucket = 1, fixed window = 2), `tokens`, `capacity`, `count`, `window_started_at`, `stage`, `blocked_until`, `token_hash`, `version` |

Plugin-owned options include `peyvast_auth_settings`, `peyvast_auth_identifier_key`, `peyvast_auth_schema_health`, `peyvast_auth_phone_identity_index_state`, `peyvast_auth_phone_identity_index_generation`, and the migration job/pause/cancel/lock/notice options. `Installer::activate()` and `Scheduler::HOOK_SCHEMA_WATCHDOG` maintain tables and indexes idempotently via `dbDelta`.

## 4. OTP lifecycle

### 4.1 New request (`POST peyvast-auth/v1/send-otp`)

The order below is the security contract; nothing may be moved earlier.

1. **REST permission** — nonce (`peyvast_auth` action) and same-origin check (`RestRouter::public_permission`).
2. **Plugin enabled** — `general.enabled`.
3. **Purpose validation** — `otp_login` or `password_reset` only.
4. **Identifier validation** — phone (canonical), email (`sanitize_email` + `is_email`), or username when the purpose permits; invalid input is itself rate-limited via the `invalid_identifier` guard.
5. **Security guard** — `Guard::evaluate( SCOPE_OTP_SEND | SCOPE_PASSWORD_RESET, ['identifier' => ...] )` over IP/network/identifier/combination buckets; denials return `security_blocked`, `send_rate_limited` or `security_unavailable`.
6. **Identity resolution** — `IdentityResolver` (phone index, user meta, `user_login`); conflicts/denials are reported as `identity_conflict`/`identity_denied` except for password reset, which stays neutral.
7. **Method availability** — `AuthenticationCapabilities`; `registration.enabled` is enforced for new accounts.
8. **Enumeration neutrality** — an unknown email for OTP login and an unknown identifier for password reset return a success-shaped response with the same cooldown/expiry shape and create/store nothing.
9. **Per-identifier lock** — `DatabaseLock::acquire( 'otp-send:{purpose}:{hash}' )`, so concurrent duplicate requests serialise.
10. **Cooldown / reuse** — an active challenge inside `resend_available_at` is returned as `restored: true` (unless `force_resend=1`, which returns the rate-limit error instead of silently reusing).
11. **Challenge creation** — a UUID challenge with an HMAC OTP digest (`OtpPolicy::hash_code`), `expires_at`, `resend_available_at`, and the guest-session hash when not logged in.
12. **Encrypted staging** — `OtpDeliveryStore::store()` writes the code and per-channel recipients as an AES-256-GCM row; failure is a fail-fast `storage_failed`/`reset_unavailable` with **no provider call**. The plaintext never reaches scheduler arguments, logs or responses.
13. **Synchronous primary delivery & non-blocking secondary email** — `OtpDeliveryHandler::deliver_now()` takes the per-challenge lifecycle lock, re-validates the challenge (exists, not consumed, not verified, not expired), and decrypts the payload. For phone inputs (and dual-channel `user_login`), SMS runs synchronously inside the request; when SMS succeeds and an optional email copy is configured, the staging row is rewritten to `email` only and offloaded asynchronously to `Scheduler::HOOK_DELIVER_EMAIL_COPY` (`OtpDeliveryHandler::deliver_secondary_email()`, sharing `Logger::request_id()` without storing plaintext codes in Action Scheduler arguments). For primary email inputs (or `user_login` SMS fallback), `wp_mail()` runs synchronously.
14. **Outcome**
    - Success: staging row deleted (or retained only for the queued secondary email until `deliver_secondary_email()` runs/expires), challenge stays valid with delivered channels recorded, response `delivery_status: delivered` with `challenge_id`, `identifier_type`, `restored`, `retry_after`, `expires_in`, `channels`, privacy-safe `information`.
    - Failure: `invalidate_and_cleanup_challenge()` invalidates the challenge and discards the payload **only after reading back `consumed_at`**; if the lifecycle lock cannot be acquired it retries once with a 1 s wait and, when still unconfirmed, keeps the payload (so a usable challenge is never left without delivery evidence) and logs `otp_delivery_cleanup_deferred`. The request returns `delivery_failed`. No background retry is scheduled.

Primary-only requests enqueue no Action Scheduler delivery job; only optional secondary email copies on phone/dual-channel OTPs enqueue `HOOK_DELIVER_EMAIL_COPY`.

### 4.2 Resend

`force_resend=1` re-enters the same flow: it invalidates the previous challenge (confirmed cleanup as above) and creates a replacement. Cooldown, rate limits, guest-session binding, expiry and attempt limits are unchanged.

### 4.3 Verification (`POST verify-otp`)

Guest-session binding and the `SCOPE_OTP_VERIFY` guard are checked first, then `OtpChallengeStore::verify_code()` runs under `SELECT ... FOR UPDATE`: it rejects consumed/verified/expired rows, compares the HMAC digest with `hash_equals`, increments `attempts` on mismatch (consuming the challenge at `security.verify_limit`, default 5), and on success stores the SHA-256 digest of a fresh 48-character token in `otp_hash` and sets `verified_at`. For existing-account `otp_login` challenges when `complete_login` is true, `verify_code()` atomically sets both `verified_at` and `consumed_at` in the same transaction and `AuthController::verify_otp()` immediately delegates to `AuthenticationSessionService::complete_verified_login()`, returning `{ logged_in: true, redirect, datalayer }` in a single REST request; otherwise the response carries `verification_token`, `user_exists`, `next_stage` (`login`/`register`), `purpose` and `identifier_type` (`POST otp-login` remains supported for backwards compatibility).

### 4.4 Delivery status (`POST delivery-status`)

Retained for compatibility. A staging row is reported as `queued` (0 attempts) or `retrying` (≥1 attempts) **only while a matching `peyvast_auth/deliver_otp` action is still scheduled** — that is what distinguishes a transaction left over from an earlier version from a failed synchronous attempt whose payload was retained by design; without a scheduled action it reports `failed`. A consumed or expired challenge reports `failed`, and a live challenge with no staging row reports `delivered` (in this data model the payload is only removed once delivery settled). When Action Scheduler itself is unavailable, the pending state is reported rather than downgraded to `failed`, so a missing scheduler can never turn a real pending delivery into a failure. It requires a valid challenge and guest-session match, and never exposes payloads, recipients or provider data. Current primary OTP requests do not need it; the frontend only polls when a response reports `queued`/`retrying`.

The same discriminator governs the cooldown-reuse response (`OtpService::response_for()`), so a user retrying inside the resend cooldown is never sent to the OTP stage for a challenge nothing will deliver.

## 5. Registration, password reset, password login, Google

- **Registration** (`POST register`): the verified token is claimed atomically (`begin_verified_token_processing`, `processing_at`, 300 s staleness window), the user is created, the token is finalised (`finish_verified_token_processing`) only after every coupled write succeeds, and the phone identity index is updated. Accepts `remember` alongside `otp-login`, `password-login`, and `google-login`, with the effective remember state enforced server-side from `authentication.stay_signed_in.mode`. Failures release the token (`release_verified_token_processing`) so the user can retry. No Action Scheduler involvement.
- **Password reset** (`POST reset-password`): a verified `password_reset` token is previewed, the password changes, sessions are revoked, and the response returns `next_stage: password`. **Password reset never authenticates the user.**
- **Password login** (`POST password-login`): phone/email/username resolution, `wp_authenticate`, account policy (e.g. multisite restrictions), remember-me and redirect handling. Security failures are recorded with progressive blocking.
- **Google login** (`POST google-login`): nonce, RS256 + JWKS (cached in a transient), issuer/audience/expiry/email-verified validation, then account linking by a keyed identity hash.
- **Session creation and post-authentication refresh:** `AuthenticationSessionService::login()` resolves `authentication.stay_signed_in.mode` (`always`, `user_choice`, `never`) server-side, clears auth cookies only when switching from a different logged-in user, sets the WordPress auth cookie (with `Core\Plugin::auth_cookie_expiration()` applying `authentication.stay_signed_in.duration_days` for remembered sessions) and current user, rotates the guest session, fires WordPress's `wp_login` action (and `rocket_clean_user()` when WP Rocket is active) before `peyvast_auth_user_logged_in`, calls `DataLayer::record_authentication()` when Data Layer tracking is enabled, and queues optional lazy phone migration. Existing-account entries entering via `RegistrationService` pass method `'otp'` (`login` event), while newly inserted accounts pass `'registration'` (`sign_up` event with `method: 'otp'`). `DataLayer` sets the `user_id` cookie (`httponly: false`, `SameSite=Lax`) and handles `datalayer.event_timing`: in `immediate` mode (default), it clears any stale pending transient and returns `{ event, method }` alongside `user_id` in the authentication REST response so `assets/js/auth.js` pushes `{ user_id }` and `{ event: 'login' | 'sign_up', method }` to `window.dataLayer` immediately on the same page before redirect; in `after_redirect` mode, it stages a 120-second one-time `peyvast_auth_dl_{user_id}` transient and outputs the consumed event in `wp_head` on the destination page. On subsequent logged-in page views `wp_head` keeps `user_id` (`cookie`/`localStorage`/`window.dataLayer`) synced, and clears `user_id` on `wp_logout` and logged-out page views. Session-changing REST endpoints (`verify-otp` with `complete_login`, `otp-login`, `register`, `password-login`, `google-login`, `logout`) return no-cache REST headers, redirect URLs, and optional `datalayer` sync metadata via `AuthController::session_success()` without purging global site or browser static-asset caches. `Redirects::nocache_auth_pages()` (on `template_redirect`, detecting `redirect.login_page_id`, `peyvast-auth/auth` blocks, Bricks `peyvast-auth` element metadata/active templates, and `?peyvast_wc_notice=`/`?peyvast_return_to=`/`?peyvast_auth_refresh=`) and `AuthState::prepare()` call `Redirects::prevent_caching()` (`DONOTCACHEPAGE`, `DONOTCDN`, `LSCACHE_NO_CACHE`, `litespeed_control_set_nocache`, `nocache_headers()`, and LiteSpeed/Nginx/CDN no-cache headers), `Redirects::nocache_auth_pages()` issues `GuestSession::ensure()` before output starts, `Core\Plugin` hooks `rocket_cache_reject_uri` via `Redirects::reject_cache_uris()`, `AdminSettingsController::clear_cache()` purges the configured login page (`clean_post_cache()`, `rocket_clean_post()`, `litespeed_purge_post`) alongside phone-meta caches, and `Redirects::logged_in_login_page()` calls `Redirects::prevent_caching()` before redirecting and only exits when a destination URL is non-empty.

## 6. REST surface

Namespace `peyvast-auth/v1`, all routes `POST` with an explicit permission callback and per-argument schemas.

- Public (nonce + same-origin): `send-otp`, `delivery-status`, `verify-otp`, `otp-login`, `register`, `password-login`, `reset-password`, `google-login`, `logout`, `security-status`.
- Admin (`manage_options` + nonce): `settings`, `security-blocks`, `migrate-user-phone`, `migration-status`, `migration-pause`, `migration-resume`, `migration-cancel`, `migration-notice`, `validate-phone-meta`, `sync-provider-balance`, `test-provider`.

Responses are `{ success, data }` with `Redirects::mark_nocache()` and `Redirects::nocache_header_map()` applied on both `RestResponse::success()` and `RestResponse::error()` (`Cache-Control: no-store, no-cache, must-revalidate, max-age=0`, `Pragma`, `Expires`, `X-LiteSpeed-Cache-Control`, `X-Accel-Expires`, `CDN-Cache-Control`, `Cloudflare-CDN-Cache-Control`); public payloads are whitelisted in `RestResponse::PUBLIC_FIELDS`, and error responses pass only `field`, `token`, `retry_after` and `client_block` through, so internal reasons never leave the server. Status mapping: `auth_disabled`/`security_unavailable`/`storage_failed`/`storage_busy`/`delivery_unavailable`/`identity_unavailable` → 503, `security_blocked`/`send_rate_limited`/`verify_rate_limited`/`security_rate_limited` → 429, `invalid_request`/`forbidden` → 403, otherwise 400.

- **Expired data & Action Scheduler hygiene:** `OtpChallengeStore::purge()` and `OtpDeliveryStore::purge_orphans()` run every 15 minutes with a 1-hour cutoff (preserving live `resend_available_at` cooldowns via index-backed queries and `NOT EXISTS` checks). `SecurityStateStore::purge()` runs every 6 hours (`500 x 40` rows per query, 2-day idle retention respecting `decay_seconds`). `Scheduler::maybe_ensure_maintenance()` throttles self-healing off frontend/REST hot paths (`action_scheduler_ensure_recurring_actions` + hourly admin/cron check), `Scheduler::purge_maintenance_data()` prunes `peyvast-auth`-group Action Scheduler rows (`complete`/`canceled` after 7 days, `failed` after 30 days) and expired plugin transients on DB-backed sites, `Scheduler::cancel_phone_migration()` passes `null` args to cancel `(job_id, attempt)` batches, - **OTP requests:** primary delivery remains synchronous (`OtpDeliveryHandler::deliver_now()` with cached Melipayamak WSDL and strict `sslverify`/`redirection=0` transport via `ProviderManager::http_post()`), while optional secondary email copies run asynchronously via `HOOK_DELIVER_EMAIL_COPY`.

## 7. Security model

- **Identifiers at rest:** keyed HMAC (`hash_hmac('sha256', "{type}:{value}", peyvast_auth_identifier_key)`); raw identifiers are never stored in security buckets.
- **Rate limiting:** `SecurityStateStore` runs token-bucket and fixed-window algorithms in one short transaction, loading `{wpdb->prefix}peyvast_auth_security_state` with a fixed dimension order (`ip`, `network`, `identifier`, `combination`), version-guarded success resets and atomic no-downgrade blocks.
- **Guest sessions:** `GuestSession` binds challenges to a rotating guest cookie; guest nonces use negative user IDs so they cannot collide with real users.
- **Delivery secrecy:** AES-256-GCM with a key derived from `wp_salt('auth')`; only the staging row holds the code, and it is deleted once delivery settles (or rewritten to `email` only until `HOOK_DELIVER_EMAIL_COPY` completes or expires).
- **Progressive blocking, replay protection and one-time tokens:** blocks escalate with a multiplier/decay policy; a verified token is single-use and processed exactly once (`processing_at`, `consumed_at`).
- **Provider hygiene:** `ProviderManager` redacts credentials/bodies in diagnostics, records duration per attempt, and registers the OTP with `Logger::add_secret()`.
- **Logging:** never contains the OTP, credentials, recipient secrets beyond masked presentation, or provider response bodies.

## 8. Background work (Action Scheduler, group `peyvast-auth`)

| Hook | Cadence | Purpose |
|---|---|---|
| `HOOK_PURGE_OTP_CHALLENGES` | 15 min | Purge expired/consumed challenges (1-hour cutoff preserving cooldowns; 200-row batches, ≤50 iterations) and orphaned delivery staging rows |
| `HOOK_PURGE_LOGS` | daily | Log retention cleanup plus `Scheduler::purge_maintenance_data()` (plugin Action Scheduler history & expired DB transients) |
| `HOOK_PURGE_SECURITY_STATE` | 6 hours | Purge stale security rows (`500 x 40` rows per run, 2-day idle retention respecting `decay_seconds`) |
| `HOOK_SCHEMA_WATCHDOG` | daily | Re-verify/repair schema and record health |
| `HOOK_MIGRATION_WATCHDOG` | daily | Re-arm a stalled migration chain and enforce timed pause auto-resume |
| `HOOK_PHONE_MIGRATION_BATCH` | chained | One migration batch (50 users) per action, idempotent, lock-serialised, pause/cancel aware, bounded retries (5) with exponential backoff, 600 s stall detection |
| `HOOK_PHONE_INDEX_REBUILD` | chained | One index rebuild batch (250 rows) per action; phases `clear_primary` → `build_primary` → `clear_legacy` → `build_legacy` → `complete`, generation-guarded so stale chains are dropped |
| `HOOK_LAZY_PHONE_MIGRATION` | per user, unique | Background lazy migration |
| `HOOK_DELIVER_EMAIL_COPY` | async | Deliver optional secondary email OTP copy via `wp_mail()` after primary SMS succeeds, reading encrypted staging and sharing `request_id` |
| `HOOK_DELIVER_OTP` | legacy only | Drains OTP delivery actions created before 1.0.1 with challenge re-validation, idempotency and per-channel retry; current requests never enqueue it |

`Scheduler::schedule_async()` and the rest of the abstraction remain available; deactivation cancels only plugin-owned actions.

## 9. Frontend

`assets/js/auth.js` drives the identifier → OTP → verify → login/register/password stages. It enters the OTP stage only when the send response reports `channels` and `delivery_status: delivered`; `queued`/`retrying` (legacy challenges only) additionally start the bounded `delivery_status` poll (≤7 attempts, exponential). Delivery failure keeps the user on the current stage. When `authentication.stay_signed_in.mode` is `user_choice`, `AuthState::render_remember_field()` renders the "Stay signed in" checkbox on the `phone` and `password` stages, `assets/js/auth.js` keeps `state.remember` synchronized across stages (preserving it across stage transitions and `Enter`-key submission), and sends `remember` with `otp-login`, `password-login`, `register`, and `google-login`. Back navigation tracks the visited stage stack, including browser Back changes; the initial phone stage delegates to browser history so the button returns to the previous page. Post-authentication redirects append a transient `peyvast_auth_refresh` query parameter for same-origin URLs via `window.location.replace()`, and `pageshow` reloads pages restored from `bfcache` (`event.persisted`); `Redirects::strip_refresh_query_arg_script()` removes `peyvast_auth_refresh` in `wp_head` via `history.replaceState`, and `AuthState`, WooCommerce, and Bricks URL helpers exclude it. Web OTP autofill and the information/privacy presentation are unchanged.

Blocks (`blocks/auth`, `blocks/back-button`) are registered from their `block.json` metadata through WordPress block APIs and render server-side. The editor script declares its `wp.data` dependency for block selection and uses server-side rendering for previews. Bricks element text controls resolve dynamic data before preparing the shared authentication state; Bricks CSS controls remain responsible for their native styling bindings. Both Bricks (**Stay signed in** group) and Blocks (**Stay Signed In** inspector panel) provide text and styling controls for the "Stay signed in" checkbox. Bricks also registers `{peyvast_auth_current_url}` (current request URL excluding `peyvast_auth_refresh`) and `{peyvast_auth_logout_url}` (delegating to `Plugin::logout_url()`, supporting optional `:redirect` or `:current` suffixes and returning empty string for guests). `LogoutMenu` registers the native **Peyvast Auth → Logout** item in Appearance → Menus (`#peyvast-auth-logout` with `_peyvast_auth_logout_redirect` item meta, hidden when logged out, rewritten to `Plugin::logout_url()` on the frontend and inside `core/navigation-link` blocks), and `Plugin::wordpress_logout_redirect()` appends `peyvast_auth_refresh=1` to internal frontend logout destinations while preserving explicit/WooCommerce redirects. Both integrations and WooCommerce use the same REST endpoints.

## 10. Privacy, uninstall, integrations

- WordPress privacy: export/erase integrate with plugin data.
- Uninstall removes plugin tables, options, transients, phone meta and scheduled actions only when `general.delete_data_on_uninstall` is enabled; multisite activation is refused, so single-site removal is the only case.
- Email delivery always goes through `wp_mail()` (with a customisable template); SMS through the seven bundled adapters (Kavenegar, Melipayamak, Msgway, Sms.ir, IPPanel API-key and username/password, and FarazSMS pattern API). Six providers (`farazsms`, `kavenegar`, `smsir`, `ippanel`, `ippanel_username_password`, `melipayamak`) also implement `BalanceProviderInterface` via `BalanceService` and `sync-provider-balance` to display and sync each selected provider's **Account Balance** directly inside the **Providers** settings tab (`peyvast_auth_provider_balances`). SMS requests use `providers.sms.timeout` (default 10 s, clamped 5–60 s). Provider tests are independent of the OTP lifecycle and never reuse a user challenge.

## 11. Known limitations and residual risks

- Provider latency is external: the send request cannot promise an absolute delivery time, only that it waits for the attempt.
- If a synchronous delivery fails and its cleanup cannot confirm challenge invalidation (the lifecycle lock is held for >6 s), the challenge stays live with its staged payload until expiry or orphan purge. It is now reported as `failed` rather than pending, and the request is logged as `otp_delivery_cleanup_deferred`.
- If `OtpDeliveryStore::store()` fails, the request fails with `storage_failed` and the challenge is invalidated without waiting for its lifecycle lock: there is no payload to retain, so a live challenge would later be read as `delivered`. A direct conditional `UPDATE` is used as the fallback and a failure to confirm it is logged as `otp_challenge_invalidation_failed` — that log is the only remaining window, and it requires the `UPDATE` itself to fail.
- Dual-channel `user_login` fallback still runs SMS then fallback email synchronously only when SMS fails; normal phone OTP requests dispatch the optional secondary email copy asynchronously via `HOOK_DELIVER_EMAIL_COPY` so SMTP latency never blocks SMS login.
- `msgfmt` is unavailable in this environment, so `.po` changes need the maintainer's tooling to recompile `.mo`.

## 12. Documentation set

| Document | Role | Status |
|---|---|---|
| `ARCHITECTURE.md` | Component, layer and flow reference | Approved |
| `STRUCTURE.md` | File and directory map | Approved |
| `document.md` | Current technical documentation (this file) | Approved |
| `CONTROLLER_AUDIT.md` | Bricks and Blocks editor controllers, render targets, and connection status | Static audit |
| `README.md` | Installation and behaviour reference | Approved |
| `SECURITY.md` | Security policy, design and reporting | Approved |
| `changelog.txt` | Release history (distribution file) | Approved for 1.1.1 |
| `readme.txt` | WordPress.org plugin readme (distribution file) | Approved for 1.1.1 |

Every document above is current for the Peyvast Auth 1.1.1 release. The two distribution files keep their parser-defined formats, so their approval is recorded in this table rather than as an in-file marker.
