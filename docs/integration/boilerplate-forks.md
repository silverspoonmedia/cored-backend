# Boilerplate forks (Cored)

Two private repos — `silverspoonmedia/cored-backend` and `silverspoonmedia/cored-frontend` — are the product-free pair a new project starts from. They are forked from this line **after** a release, with every product domain removed through `domain:remove` and its manifest, and they never carry Archivd or Microstock.

| | Backend | Frontend |
|---|---|---|
| Repo | `cored-backend` | `cored-frontend` |
| Forked from | `monolith` | `monolith-vue-workers` |
| Package source | Six private VCS mirrors, `^1.3` (`silverspoonmedia/platform` `^1.3.3`) | — |
| Registry | Ten core domains, all `package` | `src/features/registry.ts`: `features: FeatureModule[] = []` |
| Brand | `APP_NAME=Cored` | `index.html` title, `APP_NAME`/`SITE_NAME`, sidebar mark |

`monolith` and `monolith-vue-workers` keep shipping product code that does not belong in Cored. Each fork tracks its own GitHub repository (`origin/main`). In a backend checkout with `monolith` configured as the fetch-only `upstream`, use `git fetch upstream` and `git diff main upstream/main -- <path>` to review selected host changes. Port only what applies on a work branch. Do not run `git pull upstream main`: `pull.ff=only` rejects divergent histories, not every pull from the wrong remote.

## Backend workspace: who owns a change?

`monolith` is both Cored's historical upstream and the source of the shared packages. These are different update paths: port host changes selectively as above; adopt package releases through Composer. `cored-backend` and the separate `consumer-scaffold` application are independent consumers. Neither updates the other.

| Change | Owner | What to verify |
|---|---|---|
| Shared core bug | `monolith/packages/{slug}` | Reproduce with a package regression test. `monolith/scripts/publish-packages.ps1` publishes releases to private mirrors; never patch a mirror or `vendor/`. |
| One application's behavior | That consumer's `app/` or `config/` | Check its overrides and contributors first. Test the affected behavior in that application only. |
| Defaults for future clients | `monolith/client-scaffold/` | Test the template with `ConsumerScaffoldTest`. Compare existing hosts separately; never overwrite them with the template. |
| Upstream host improvement for Cored | `cored-backend` | Review the upstream diff, exclude product code and test the port against Cored's installed packages. |

For each consumer adopting a release, compare its `composer.json` constraints and repositories with the versions and source references in its own `composer.lock`. Review the lockfile diff and run the affected integration tests in that checkout. Matching core versions do not imply identical dependencies: `consumer-scaffold` also requires `silverspoonmedia/pdf-tools`.

Core Hub is a separate runtime relationship. `monolith/docs/integration/core-hub.md` defines the contract; `core-hub-backend` runs the service outside this workspace. Neither consumer owns the Hub.

Invoke `@workspace-relations` manually in Cored for cross-project work.

## How a fork was made

Not a delete. Both copies ran the reviewed manifests:

1. Unlock the product entries in `config/domains.php` (`locked => true` → `false`), fork copy only.
2. Dry-run the manifests until `unresolved` and "references no manifest entry covers" are both empty.
3. `domain:remove Microstock --force`, then `domain:remove Archivd --force` — child first, the parent refuses while its subproduct is registered.
4. Sweep what the commands cannot see (locale packs, `.env` product keys, product-only dependencies), then swap the tree to the consumer shape: `client-scaffold/*` for the host directories, the six `silverspoonmedia/*` VCS mirrors for the former `packages/` tree, and their release tags in place of the path repositories.

`consumer-scaffold` and `monolith/client-scaffold` share this bootstrap (Cored itself uses `env:install`): `post-create-project-cmd` and `composer run setup` run `scripts/initialize-environment.php`, which takes the guarded writer lock, generates only an empty `APP_KEY`, is idempotent when `.env` already has a key, and fails closed (exit 1) when the installed `silverspoonmedia/platform` lacks `EnvironmentMutationGuard::locked()` (`^1.3.3`) or a pending journal exists.

The SPA half is the same manifest (`spa:` entries). The backend's scan reads the sibling directory name from `config/domains.php` `siblings.spa`, so a fork pair scans its own `cored-frontend` instead of reporting the SPA unverifiable forever.

## Extending it without editing a package

| Seam | Where a fork adds it |
|---|---|
| Settings group | `app/` `SettingContributor` + `SettingCatalog::register()` |
| Menu node | `app/` `MenuContributor` + `MenuContributorRegistry::register()` |
| AI consumer / ledger FK | `config(['ai.consumers' => …, 'ai.ledger_fk_targets' => …])` from the fork's provider |
| Upload proxy | `config(['storage.upload_proxy' => …])` |
| Kernel behavior | a class under the fork's `app/Support/...` — its PSR-4 prefix wins the race |
| SPA screen | `src/features/{name}/` implementing `FeatureModule`, one `registry.ts` line, one pack per live locale |

Two forks registering the same field keys do not collide: `SettingCatalog` merges definitions by registry key and the serialized path config carries the fork's own namespace. `scripts/run-vcs-consumer-check.php` proves all of it on a throwaway copy, including two colliding contributors, before each release.

| Code | Config | Tests | Pakem |
|---|---|---|---|
| `client-scaffold/` (backend host shape) · `src/features/` (SPA) | `config/domains.php` (`siblings`), `vendor/silverspoonmedia/platform/config/storage.php` | `ConsumerScaffoldTest`, `DomainUninstallManifestTest`, SPA `scripts/check-features.mjs` | [reference-fork-seams.md](reference-fork-seams.md) · [reference-package-seams.md](reference-package-seams.md) · [client-project.md](client-project.md) |
