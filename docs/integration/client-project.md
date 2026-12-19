# Building a client project

A project on the Silverspoon core installs the packages with Composer and keeps only its host directories. The kernel arrives through `vendor/silverspoonmedia/platform` — never a copied `core/`. Use `monolith/client-scaffold/` for new projects. Cored's older `client-scaffold/` snapshot lacks the guarded bootstrap. This repo is one such project already built: it has the six VCS repositories, the nine host PSR-4 prefixes and the consumer registry.

| Mode | When | `repositories` |
|------|------|----------------|
| **VCS tag** | A real project, no access to the source repo — the normal case | Six `{"type": "vcs", "url": "https://github.com/silverspoonmedia/{slug}.git"}` entries + `"silverspoonmedia/{slug}": "^1.3"` |
| **path** | A dev sandbox consuming a local checkout's install (a fork has no `packages/`) | `{"type": "path", "url": "../cored-backend/vendor/silverspoonmedia/*", "options": {"symlink": true}}` |

Both install the same code; only Composer's source differs. `DomainManager` resolves the install directory, so registry paths follow the mode and nothing else does. **The mirrors are private** — `composer config --global github-oauth.github.com <token>` once.

The current release line is **`v1.3`**; a consumer's caret range is `^1.3` (`silverspoonmedia/platform: ^1.3.3` where the guarded environment writer is required). `ConsumerScaffoldTest::test_the_scaffold_requires_the_same_caret_line_as_the_root()` fails when the template lags the root, and `scripts/run-vcs-consumer-check.php` proves a real install resolves the tag. In `consumer-scaffold` and the upstream template (both declare `^1.3`), `post-create-project-cmd` and `composer run setup` also run `scripts/initialize-environment.php` before migrating: it takes the shared writer lock, refuses a pending journal, fills an empty `APP_KEY` without touching other assignments, is idempotent when `.env` already has a key, and **fails closed** (exit 1) when `silverspoonmedia/platform` lacks `EnvironmentMutationGuard::locked()` (`^1.3.3`), a template key would be reused, or a pending journal blocks the write.

## The registry is the contract

`config/domains.php` names the ten core domains, each with its package:

```php
'Identity' => [
    'kind' => 'core',
    'package' => 'silverspoonmedia/platform',
    'path' => 'vendor/silverspoonmedia/platform/src/Domain/Identity',
    'routes' => 'vendor/silverspoonmedia/platform/routes/identity.php',
    'web' => 'vendor/silverspoonmedia/platform/routes/web-identity-oauth-callback.php',
    'provider' => 'vendor/silverspoonmedia/platform/src/Providers/Domain/IdentityServiceProvider.php',
],
// Navigation, Notification, ActivityLog, ErrorLog, PaymentGateway, Currency, Service, Inference, Ai …
```

1. **Paths point at the install, not at the source repo.** A consumer has no `packages/`.
2. **Order is route load order.** `packageApiRoutePaths()` walks the registry; alphabetizing moves URIs.
3. **No product domain.** Archivd and Microstock are the source repo's sellable surface; an entry would make `domain:list` report a domain that cannot boot.

## Route assembly

Packages never call `loadRoutesFrom`; the project mounts them:

```php
// routes/api/v1.php
foreach (app(App\Support\Domain\DomainManager::class)->packageApiRoutePaths() as $packageRouteFile) {
    require $packageRouteFile;
}
require __DIR__.'/v1/client.php';
```

`packageApiRoutePaths()` returns every registry `routes` file plus the kernel's cross-domain surface — `vendor/silverspoonmedia/platform/routes/kernel-*.php` (settings, product activations, domain access, broadcast auth, batch), unnamed by any registry entry. `routes/web.php` mirrors it with `packageWebRoutePaths()`.

## Override hooks

The project wins the PSR-4 race: its own `app/` must be declared **before** the package copy.
```json
"psr-4": { "App\\": "app/", "App\\Support\\": "app/Support/", "App\\Http\\": "app/Http/",
  "App\\Repositories\\": "app/Repositories/", "App\\Traits\\": "app/Traits/", "App\\Rules\\": "app/Rules/",
  "App\\Exceptions\\": "app/Exceptions/", "Database\\Factories\\": "database/factories/",
  "Database\\Seeders\\": "database/seeders/" }
```

Drop a class in `app/Support/Storage/Foo.php` and it replaces the kernel's; forget the prefix and it loses to the packaged copy. The scaffold declares all nine (`ConsumerScaffoldTest` guards it).

## The provider a consumer must register

`App\Providers\KernelServiceProvider` carries the kernel runtime: config merges, the seam registries, the CRUD repository binding, the CORS service, `domain:list`, `encryption:flush-decrypted-cache`, storage directories, the migration publish tag. It is **deliberately absent from `extra.laravel.providers`** — auto-discovery would boot it in the source repo too and discard a resolved registry. The scaffold lists it in `bootstrap/providers.php`; every binding sits behind `! $this->app->bound(...)` on both sides.

| Owner | Groups |
|-------|--------|
| Kernel (`mergeConfigFrom`) | `platform`, `spa-routes`, `localization`, `services`, `hcaptcha` |
| Package (`mergeConfigFrom`) | `navigation`, `notifications`, `payment`, `payment-routing`, `service`, `ai`, `inference`, `errorlog` |
| Project (`config/`) | `app`, `auth`, `broadcasting`, `cors`, `database`, `domains`, `encryption`, `filesystems`, `jwt`, `lookup`, `mail`, `oci`, `permission`, `session` |

The project groups name a key, connection or transport the kernel cannot invent; a missing one resolves `null` at the first request that reads it. Never copy a kernel group into `config/` — `mergeConfigFrom` is shallow, so the copy shadows the default for every key it omits.

The kernel's tables are **host-owned** (`users`, `sessions`, `cache`, `jobs`, `permission_tables`, `system_settings`, `identity_oauth_accounts`, `product_activations`, `product_analytics`, `product_domain_visibilities` …): the scaffold ships their migrations, or `vendor:publish --tag=silverspoon-platform-migrations` once a project has its own baseline. Every other package calls `loadMigrationsFrom`.

## Extension seams and the fork recipe

A fork runs with **no product domain**: settings and menu contributors, `ai.consumers` / `ai.ledger_fk_targets`, `storage.*`, the share-URL class and the SPA `FeatureModule` are all filled by the product's own provider. `KernelProductNeutralityTest` guards package neutrality in the source repo. Seam table, empty states, `domain:remove` recipe: [reference-fork-seams.md](reference-fork-seams.md). Boilerplate forks: [boilerplate-forks.md](boilerplate-forks.md).

## Verification

```sh
php artisan domain:list        # ten core, zero product
php artisan route:list --path=api/v1
php artisan migrate --force
```

`php -d memory_limit=1G scripts/run-consumer-scaffold-check.php` (source repo) runs that sequence on a temp copy of `client-scaffold` (path repositories, plus the scaffold's own `tests/`, which need the copy's `vendor/`), checks `encryption:flush-decrypted-cache` exits non-zero without a context, and asserts one real `POST /api/v1/auth/login` answers 422 with a translated sentence. The path-rewriting scaffold run cannot catch a lagging mirror, which is what `scripts/run-vcs-consumer-check.php` is for: with a GitHub token it installs from the six VCS mirrors and checks the resolved tags against `VCS_CONSUMER_RELEASE` (verify the upstream script targets `v1.3.x` first), the registry, the URIs, that 422, and the extension seams (two colliding contributors, an `ai.consumers` row, a host `UserPresenter` override).

## What is retired

There is no `core/` subtree: `update-core.sh` and `push-core.sh` are deleted and `CoreScriptTest` fails if either returns. Mirrors come only from `scripts/publish-packages.ps1`; see [reference-package-seams.md](reference-package-seams.md#distribution-rules).
