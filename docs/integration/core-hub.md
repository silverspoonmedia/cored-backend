# Core hub — consumer brief

This install is a **consumer**: it keeps its own `users`, JWT, session and SPA,
and learns what a core hub knows through signed pushes and a signed pull — never
a shared database. The kernel ships the contract; this repo binds the two ends.
Deep dive: [reference-core-hub.md](reference-core-hub.md).

## Shape

```mermaid
flowchart LR
  subgraph H["hub (core-hub-backend, another repo)"]
    HO[("core_hub_outbox")] --> Q["queue hub-outbound"]
    HT["/internal/v1/* read surface"]
  end
  subgraph C["cored-backend (this install)"]
    CM["/internal/v1/identity/sync\n/internal/v1/entitlement/change"]
    CB["CoreHubReceiver = IdentityLocalRepository"]
    CL["CoreHubClient = HttpHubClient"]
    BR["api/v1/core-hub/entitlement (SPA read)"]
  end
  Q -- "POST, HMAC-SHA256" --> CM
  CL -- "GET, HMAC-SHA256 (pull fallback)" --> HT
  BR --> CB
```

| Piece | Where |
|---|---|
| Push receiver | `app/Support/CoreHub/IdentityLocalRepository.php`, bound as `CoreHubReceiver` |
| Pull client | `app/Support/CoreHub/HttpHubClient.php`, bound as `CoreHubClient` |
| Wiring | `app/Providers/ConsumerHubProvider.php`, listed in `bootstrap/providers.php` |
| Local mirror | `users.external_id` + `identity_version`; `core_hub_entitlements` |
| SPA read | `GET /api/v1/core-hub/entitlement` in `routes/api/v1/client.php` |
| Machine mount | `bootstrap/app.php`, `throttle:internal`, kernel route file |

`bootstrap/app.php` mounts the kernel route file directly — `DomainManager` no
longer publishes a path for it — never through `packageApiRoutePaths()`, whose
group carries the browser middleware.

## Config

`config/core_hub.php` adds only the keys this install owns; the kernel's
`client`, `hub.base_url`, `hub.consumer` and `inbound.consumers` still merge
shallow from `vendor/silverspoonmedia/platform/config/core_hub.php`.

| Key | Meaning |
|---|---|
| `hub.base_url`, `hub.consumer`, `hub.product`, `hub.secret` | where to pull from and who this install is on the hub |
| `inbound.consumer`, `inbound.secret` | the same pair, as the hub registered it for pushes |
| `mirror.cache_seconds` | freshness of the local mirror read; a push forgets the key |
| `mirror.model` | optional host model carrying `external_id` besides `users`; `null` here, because `product_analytics` is a per-bucket aggregate with no per-person link |

`ConsumerHubProvider::boot()` publishes the inbound pair into
`core_hub.inbound.consumers` — the only place a consumer secret is written, so a
committed file never holds one.
## Wire contract

Every machine call carries `X-Core-Hub-Consumer`, `X-Core-Hub-Timestamp` and
`X-Core-Hub-Signature` — HMAC-SHA256 over `{ts}.{METHOD}.{path}.{sha256(body)}`
with the per-consumer secret, refused outside ±300 s.

| Direction | Method | Path |
|---|---|---|
| hub → this install | `POST` | `/internal/v1/identity/sync` |
| hub → this install | `POST` | `/internal/v1/entitlement/change` |
| this install → hub | `GET` | `/internal/v1/identity/{externalId}`, `/internal/v1/entitlement`, `/internal/v1/gateway/credentials` |

A refusal is a bare `401` with one message, so a probe cannot tell a bad key from
a replayed timestamp.

## Degradation

| Failure | Behaviour |
|---|---|
| hub unreachable on a pull | `withFallback()` answers from the mirror and the SPA read sets `X-Hub-Stale: 1` |
| hub and mirror both empty | `404` (`api/common.core_hub_mirror_empty`), never a `500` |
| signature invalid | `401`, no state change; the hub's outbox retries |
| receiver missing | `501`; the hub's outbox retries — a wiring gap, not a data error |
| version older than the stored one | receiver keeps the newer snapshot (idempotent replay) |
| no hub configured at all | registry stays empty; `X-Hub-Unconfigured: 1`, mirror answers |

## Gates

```sh
php artisan test --filter=CoreHub
php artisan test --filter=Locale
php artisan route:list --path=internal
php artisan route:list --path=api/v1/core-hub
```
