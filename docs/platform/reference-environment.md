# Environment configuration — reference

Detail behind [environment.md](environment.md): the file set, the value-type contract, profile switching, config caching, and the per-profile differences.

## Files

| File | Purpose |
|------|---------|
| `.env.example` | Master catalog (all keys + comments). Sync profile templates when keys change. |
| `.env.{local,staging,production}.example` | Committed profile templates |
| `.env` | Active (gitignored) — Laravel reads this |
| `.env.profile` | Active profile name |
| `.env.{local,staging,production}` | Machine snapshots (gitignored) |

All four committed templates share the **same section layout** (Application → Localization → Maintenance mode → PHP built-in server → Password hashing → Web frontend layout → JWT API authentication → Auth defaults & two-factor authentication → Encryption → Logging → Database → Session → Queue, cache & drivers → Mail → Object storage → hCaptcha → Notifications & realtime → Discord OAuth → Payments & checkout → AI providers). Sections use `# ---` headers; subsections use `# ·` markers. See [`.env.example`](../../.env.example) for the canonical order and comments.

**Assignment key parity (mandatory):** master, all three profile templates, and `EnvironmentVariableCatalog::types()` must expose the **same set of live `KEY=` assignments**. A commented `# KEY=…` line does **not** count — `env:curate` only sees real assignments in the active profile template, so a key that exists only as a comment (or only in master) becomes an orphan in `.env`. Values may still differ per profile (`APP_DEBUG`, drivers, proxy URLs, etc.). There is no host-side parity test: verify with `env:curate --dry-run` and a template key diff after editing.

**Storage env:** the generic `s3Private` disk reads `S3_PRIVATE_*` from `config/filesystems.php`; those keys are not live assignments in the env templates. Set them manually only when `FILESYSTEM_DISK=s3Private` (or add them to every template and `EnvironmentVariableCatalog::types()` together). Product domains add their own disk and env block from their provider; nothing product-specific is baked into this host.

## Quick start

```bash
composer install
php artisan env:install local
# set APP_URL, DB_*, secrets…
php artisan migrate
php artisan db:seed
```

**PHP 8.4 is required, not 8.3.** `composer.json` declares `php: ^8.4` and the lock file enforces it: `silverspoonmedia/pdf-tools` (dev-main) and `symfony/*` 8.1 both require `^8.4`, so `composer install` on 8.3 stops with `Your lock file does not contain a compatible set of packages`. `.github/workflows/ci.yml` pins the same version on the runner ([reference-tooling.md — CI](reference-tooling.md#ci-github-actions)).

`env:install` copies the template, seeds the snapshot, sets profile, and generates `APP_KEY`, `JWT_SECRET`, and `ENCRYPTION_BLIND_INDEX_PEPPER` (filled, double-quoted via the guarded env writers — not bare `jwt:secret`).

## Value types

Defined in `EnvironmentVariableCatalog`:

| Type | Format |
|------|--------|
| string | Always double-quoted (`APP_ENV="local"`) |
| bool | `true` / `false` unquoted |
| int | Digits unquoted |
| null | `null` unquoted |

Empty secrets or optional string overrides use `KEY=""`. When adding keys: update `.env.example`, all three profile templates, and `EnvironmentVariableCatalog::types()` with a **live assignment** in every file (not a commented example).

`EnvironmentVariableCatalog::formatRawValue()` is the single formatter for template values. `env:curate` is additive by default and never rewrites existing assignments, so it does not heal unquoted values written by external tools — use the guarded writers (`env:install` / profile seeding) or edit the value after `env:backup:create`.

## Application keys

| Variable | Role |
|----------|------|
| `APP_KEY` | Active Laravel encryption key |
| `APP_PREVIOUS_KEYS` | Retired keys after rotation (decrypt still works) |
| `SPA_URL` | Public origin of Cored Frontend (no trailing slash). OAuth `return_to` allowlist (with `APP_URL`), `SpaPublicUrl` mint origin, and a CORS origin (`config/cors.php`). Empty falls back to `APP_URL` + the surviving server endpoints and disables SPA OAuth return. Minting matrix: [vue-workers-spa — Production URL minting](../integration/reference-vue-workers-spa.md#production-url-minting-spa_url). Local dev with the Vite SPA at `http://localhost:5173` and the API via a Cloudflare Tunnel host: set `SPA_URL=http://localhost:5173` so the browser origin is in the CORS allowlist (staging shares one domain, so it is already covered). |
| `CORS_EXTRA_ORIGINS` | Comma-separated extra browser origins appended to the CORS allowlist (`config/cors.php` `allowed_origins`) on top of `APP_URL` + `SPA_URL`. Use for Cloudflare Workers preview URLs, localhost dev, or any additional SPA origin the API should accept. Each entry is trimmed and trailing-slash-normalized; empty segments are dropped and duplicates collapsed. Empty string = no extras. Keep explicit — `supports_credentials = true` forbids a wildcard origin. |

`key:generate` initializes an empty `APP_KEY`; rotating an existing key requires `--force`, which appends the current key to `APP_PREVIOUS_KEYS` before writing the new key under the writer lock and transactional backup. Implementation: `EnvironmentKeyWriter` (verified writes; quoted values intact).

`env:install` / profile secret seeding writes `JWT_SECRET` through the guarded profile flow (`EnvironmentProfileManager::activateBytes()`, double-quoted via `EnvironmentDocument::replace`). Do **not** rely on standalone `jwt:secret` for on-disk writes — the package writes unquoted `JWT_SECRET` / `JWT_ALGO` and is not mutation-guarded.

## Switching profiles (local)

| Command | Purpose |
|---------|---------|
| `env:install {profile}` | Fresh from template (refuses existing active/snapshot without `--force`; `--force` prompts and retains a backup) |
| `env:switch {profile}` | Save current → load target snapshot (bootstraps from template when missing); clears config cache |
| `env:switch` / `--list` | Show active / list snapshots |
| `env:curate` | Append missing template keys; existing bytes untouched. Dry-run lists added/orphan names and line numbers only |
| `env:restore {id?} [--reconcile] [--discard]` | Restore pending backup (latest by default); legacy backups require `--reconcile`; `--discard` drops the backup |
| `env:backup:create [--include-snapshot]` | Manual pending backup before hand-editing `.env` |

**Always edit active `.env`.** Bootstrap uses `LoadMonolithEnvironmentVariables` so Laravel does **not** silently load snapshot `.env.local` when `APP_ENV` is preset (Laragon trap).

### Transactional backup

`env:install`, `env:switch`, `env:curate`, and `key:generate` record a pending backup under `storage/framework/env-backups/pending/` before mutating files. On success the backup is committed and deleted; a forced `env:install --force` retains its backup for review. On failure files are rolled back and the backup is kept for `php artisan env:restore`.

The pending journal blocks further env mutations until you run `env:restore` (restores files and keeps the backup) then `env:restore --discard`, or run `env:restore --discard` directly to drop it without restoring.

`env:install --force` prompts for confirmation (unless `--no-interaction`) and retains a pending backup when it resets existing files.

### Integrity contract (2026-12 hardening)

- **Single writer lock.** Every mutation (install, switch, curate, key rotation, backup, restore, discard) runs under one exclusive `flock` on `storage/framework/env-backups/writer.lock`. A second process is rejected while the lock is held. Nested calls re-enter the same lock.
- **Journal before mutation.** Each transaction records `meta.json` (version 2) with per-target SHA-256 and presence flags. Absent files are recorded so rollback removes files that did not exist before. Journal and backups are written under `storage/framework/env-backups/` (private, not in `public/`).
- **Verified writes.** Files are staged as `.env-txn-*` in the target directory, flushed, verified, and renamed over the target. The target is never deleted first. A failed rename leaves the original file intact and no staging file behind.
- **External change detection.** If a file changes between observation and replacement, the operation stops. Rollback refuses to overwrite a file that changed outside the transaction; the backup is kept.
- **Curate is additive by default.** `env:curate` appends missing template assignments at the end and never rewrites existing bytes. Duplicate assignments or invalid syntax are refused before any write. Reordering requires `--layout`, which moves whole assignments with attached comments, preserves orphan order, and refuses (`UNSAFE_LAYOUT`) if reordering would invert `${VAR}` references or change parsed values.
- **Dry run shows names and line numbers only.** `env:curate --dry-run` prints counts plus `+ KEY (line N)` for keys that would be added and `~ KEY (line N)` for orphans. It prints no values and writes nothing.
- **Snapshot divergence.** `--sync-snapshot` refuses (`SNAPSHOT_CONFLICT`) when an existing snapshot matches neither the active file before curation nor the curated result. Overwriting requires `--sync-snapshot --replace-snapshot`; `--replace-snapshot` alone is refused.
- **Pending journal blocks mutations.** `--force-past-backup` cannot bypass a non-`manual` transaction or a profile conflict.

### Legacy backups and reconciliation

Backups created before version 2 have no verified profile metadata (`state: legacy`). They are readable with `env:restore --list`, but `env:restore` refuses to restore them without `--reconcile`. Procedure:

1. `php artisan env:restore --list` and confirm the ID, operation, and file count. Do not print file contents.
2. Compare the backup against the live `.env` by hash or by running `php artisan env:curate --dry-run` after restore, not by reading values into a ticket or chat.
3. `php artisan env:restore <id> --reconcile` restores the files and aligns `.env.profile` with `APP_ENV`.
4. `php artisan env:restore <id> --discard` once verified.

Content that was lost before this hardening (for example, values overwritten by an old `env:curate` or silent snapshot overwrite) cannot be recovered unless a valid backup or snapshot still exists. Check snapshots (`.env.{local,staging,production}`) and pending journals before assuming loss is permanent.

### Curate layout

```bash
php artisan env:curate --dry-run      # preview keys added / orphans (names and line numbers only)
php artisan env:curate                # append missing template keys; existing bytes untouched
php artisan env:curate --layout       # explicit reorder; refused if it would change anything
php artisan env:curate --sync-snapshot                        # refuses a divergent snapshot
php artisan env:curate --sync-snapshot --replace-snapshot     # explicit overwrite
```

Layout source: **active profile template** (`.env.profile` → `.env.{profile}.example`). Existing values and quoting are kept byte-for-byte; additive mode only appends assignments whose keys are missing. `--layout` reorders whole records to template order with orphan keys after them in original relative order, and refuses if parsed values or `${VAR}` dependencies would change. Orphan keys stay in place in additive mode.

AI agents: the exact phrase **`curate the env`** must use `env:curate` (dry-run first) — never hand-edit `.env` for layout. See [AGENTS.md](../../AGENTS.md).

### Known behaviors (QA-verified)

| Behavior | Detail |
|----------|--------|
| Pending backup after failure | `env:restore` rolls back files but **keeps** the pending folder until `env:restore --discard` |
| Blocked operations | Any pending journal blocks `env:install`, `env:switch`, `env:curate`, `key:generate`, and backup creation; `--force-past-backup` bypasses only a manual pending backup, not an unresolved transaction or profile conflict |
| `force-past-backup` | Bypasses a manual pending backup but can leave **stale** pending dirs; only the latest is restored by `env:restore` without an id |
| Snapshot staleness | Editing `.env` does not update `.env.{profile}` until you switch away (save-on-switch) or `env:curate --sync-snapshot` |
| `APP_ENV` typo | A misspelled `APP_ENV` (e.g. `lcoal`) silently disables `LocalSettingsSeeder` (`environment('local')` guard), so dev-only overrides such as `platform.notifications.delivery=realtime` never apply and the bell falls back to polling. Verify with `php artisan tinker --execute="echo app()->environment().' / '.setting_config('notifications.delivery');"` → expect `local / realtime`; fix by correcting `.env` then `php artisan config:clear && php artisan db:seed --class=LocalSettingsSeeder` |
| Duplicate keys in `.env` or template | Refused with `Duplicate environment assignment.` before any write (including dry-run); the active file stays untouched |
| Orphan keys | Keys in `.env` but not in the **active profile template** are preserved in place and reported as orphans (`~ KEY (line N)` on dry-run); `--layout` moves them after template keys in their original relative order. Catalog Tier A keys landing here usually mean **profile template drift** (violates assignment key parity above). Genuine orphans are true extras or retired leftovers after an env→settings/DB migration. Drop orphan keys after confirming Settings rows exist (`php artisan db:seed --class=SettingsSeeder` then LocalSettingsSeeder on local); AI transport legacy env pairs are imported by `php artisan ai:import-legacy-env` or seeded locally with `AiConnectionSeeder` plus `database/seeders/data/ai-connections.local.php` |
| Existing values and quoting | Additive curate appends missing template assignments only; existing lines (including unquoted strings) are never rewritten. Compose the new value before writing if a template default is not desired |
| First switch to a profile | If no snapshot exists, bootstraps from `.env.{profile}.example` (fresh secrets, not a copy of current `.env`) |
| `jwt:secret` standalone | Not wrapped by the mutation guard; writes unquoted values — prefer guarded install/profile seeding or `env:backup:create` then edit the value |
| `env:backup:create` | Creates a pending backup **without** mutating files (optionally `--include-snapshot`); blocks other env commands until `--discard` |

## Config caching

When `bootstrap/cache/config.php` exists, `.env` is ignored for config.

| Command | Use |
|---------|-----|
| `config:clear` | Local — live `.env` |
| `config:verify-secrets` | Check secrets (`--fresh` against `.env`) |
| `config:rebuild` | **Preferred** — clear → verify → cache → re-verify |

Never bare `config:cache` without verify. After secret changes: `config:rebuild` then `php artisan oci:kms-verify` if using KMS.

## Profile differences (high level)

| Variable | local | staging/production |
|----------|-------|--------------------|
| `APP_DEBUG` | true | false |
| `SESSION_SECURE_COOKIE` / encrypt | false | true |
| OCI KMS credentials | `.oci/testing/` + testing vault pair | `production`: `.oci/production/` + production vault pair; `staging` uses the testing folder and pair |
| `HCAPTCHA_SITEKEY` / `HCAPTCHA_SECRET` | optional / false | required when enabled in Settings |
| Cache/queue | database | redis |
| Tier B settings seed | `LocalSettingsSeeder` + [settings-local.php](../../config/settings-local.php) (after `SettingsSeeder`) | `SettingsSeeder` + config literals only |

On **local**, `php artisan db:seed` applies dev overrides (realtime notifications) via `LocalSettingsSeeder` — no Tier B keys in `.env`. See [reference-settings.md — Seeding](reference-settings.md#seeding).

## JWT lifecycle (SPA identity)

SPA identity is the HttpOnly `__Host-spa_jwt` cookie (JWT) minted on the API origin, **not** the Laravel session cookie — the removed Blade identity bridge used `auth_token`. Session still needs secure/encrypt settings for the surviving server endpoints (CSRF/flash).

| Variable | Role |
|----------|------|
| `JWT_SECRET` | Signing secret (Tier A — env only) |

Operational JWT knobs (TTL, refresh skew, blacklist grace) live in **Settings → Platform** (`system_settings`). See [settings.md](settings.md) and [configuration-policy.md](configuration-policy.md).

See [identity](../domains/identity/reference.md#configuration). The Blade-era silent-refresh cookie bridge is gone; the SPA refreshes the `__Host-spa_jwt` cookie through `/api/v1/auth/refresh` — [vue-workers-spa.md](../integration/vue-workers-spa.md).

## Production checklist

- `APP_ENV=production`, `APP_DEBUG=false`
- Secure session cookies; `JWT_SECRET` set
- Prefer non-zero **Settings → Platform** `platform.jwt.blacklist_grace_period` so concurrent SPA requests survive a token refresh
- `config:rebuild`; `oci:kms-verify` if OCI
- Liveness: `route:list --path=api/ping` shows `GET /api/ping`
- Network exposure: firewall / reverse proxy as needed (no in-app shared-secret API perimeter)

## Testing environment

PHPUnit: `APP_ENV=testing` (`phpunit.xml` `force="true"`), sqlite, CSRF bypass for web proxy tests. Tests that `putenv` another env (e.g. bootstrapping a second app) must restore process env in `tearDown`. Prefer `composer test`. See [database-safety.md](database-safety.md).

The suite does not need a populated `.env`: every value it depends on comes from `phpunit.xml` or the process environment. CI creates an empty `.env` anyway, because Laravel's `LoadEnvironmentVariables` otherwise asks phpdotenv for a missing file on every boot and PHPUnit reports the suppressed read as a warning — 36 of them, one per test, which hides the four `skipped` cross-repo locale guards. Do not read that warning as a corpus defect. Details: [reference-tooling.md — CI](reference-tooling.md#ci-github-actions).

Payment: `checkout_mode` derived from active channels at runtime — see [payment-gateway](../domains/payment-gateway/README.md). After editing the routing policy YAML (`vendor/silverspoonmedia/billing/resources/routing/price.yaml`), run `php artisan payments:sync-routing-policy` (or use the admin **Sync routing policy** button). Channel fee bearer and reporting timezone are in **Settings → Platform**. Encryption env: [envelope-encryption.md](envelope-encryption.md).

## Persistent error log

Retention and enable/disable are in **Settings → Platform** (`errorlog.*` registry keys). Independent of `LOG_CHANNEL` file logs. Domain guide: [error-log](../domains/error-log/README.md).

## Runtime settings (Web UI)

Operational knobs (JWT TTLs, upload limits, notification delivery, etc.) live in **`system_settings`** and are edited via **Administration → Settings**. They are **not** `.env` variables — see [configuration-policy.md](configuration-policy.md). Runtime reads use a forever-cached snapshot (`setting_config()`). Full inventory: [reference-settings.md](reference-settings.md).

The backend no longer carries any `VITE_*` keys. Vite belongs to the SPA build, so `VITE_PUSHER_*` / `VITE_API_BASE_URL` / `VITE_HCAPTCHA_SITE_KEY` live in `cored-frontend/.env` — see [vue-workers-spa.md](../integration/reference-vue-workers-spa.md#env-vars). They must still be **literals** mirroring the backend's `PUSHER_*` values, because Vite does not expand `${PUSHER_*}` at build time. If an old `.env` still has them, `env:curate --dry-run` reports them as orphan keys; delete them.

After the env→settings migration, a local `.env` may still contain **orphan** operational keys (reported as orphans, left in place) when it has Tier B vars removed from templates. Safe to delete them — live values are in `system_settings`. After template sync (`env:curate --sync-snapshot`), a clean local `.env` should show **0 orphans**; do not re-add Tier B keys. Product domains that add upload-proxy vars do so through their own provider and env catalog extension; nothing product-specific is baked into this host.

## Related

- [environment.md](environment.md) — brief
- [configuration-policy.md](configuration-policy.md) — env vs DB tiers, cache contract
- [settings.md](settings.md)
- [octane.md](octane.md)
- [domains/error-log/README.md](../domains/error-log/README.md)
