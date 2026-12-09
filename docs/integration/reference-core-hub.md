# Core hub — consumer wire and test inventory

Deep dive for [core-hub.md](core-hub.md). It holds the byte-level contract, the
receiver's state machine and this install's test inventory. The hub's registry,
outbox and flush command live in `core-hub-backend`; they are not part of this
repo.

## Signature

```
X-Core-Hub-Consumer:  <consumer key registered on the hub>
X-Core-Hub-Timestamp: <epoch seconds>
X-Core-Hub-Signature: hex(HMAC-SHA256(secret, "{ts}.{METHOD}.{path}.{sha256(body)}"))
```

- `path` is `getPathInfo()` — the URL path **without** the query string. A caller
  that sends `?x=1` signs `/internal/v1/entitlement`. The query is outside the
  signed text on purpose: a GET has no body, the path binds the endpoint, the
  timestamp bounds replay, and the body hash covers every POST payload.
- A body-less GET signs `sha256("")`, never a JSON `{}` — the receiver hashes the
  raw content it got, so an empty body and a caller who signed `{}` differ.
- `HubSignature::TOLERANCE_SECONDS` is 300. A stale or future timestamp is a
  `401` even when the HMAC matches.
- Header names live on `App\Support\CoreHub\HubSignature` (`HEADER`,
  `TIMESTAMP_HEADER`, `CONSUMER_HEADER`); never hard-code them in a route or a
  client.
- `HttpHubClient` signs every pull with the same scheme, so the hub verifies
  this install exactly the way this install verifies a push.

## Receiver middleware

`App\Http\Middleware\RequireCoreHubSignature` is the kernel class, mounted from
`vendor/silverspoonmedia/platform/src/Http/Middleware/`; this install carries no
host override. It answers one `401` sentence
(`api/common.core_hub_signature_invalid`) for every cause, so a probe cannot tell
an unknown consumer from a replayed timestamp.

The secret comes from `core_hub.inbound.consumers`, an array
`{consumer key => secret}`. `ConsumerHubProvider::boot()` writes exactly one pair
from `CORE_HUB_INBOUND_CONSUMER` / `CORE_HUB_INBOUND_SECRET`; the tracked
`config/core_hub.php` holds only the scalar env names, so a committed file never
carries a secret. An install with the pair empty accepts no pushes — every request
is a `401` before the receiver is touched.

## Receiver state machine

`IdentityLocalRepository` implements `CoreHubReceiver`, so a push lands on the same
class the SPA read uses. Two payloads, four branches each:

| Push | Condition | Result |
|---|---|---|
| identity | no local `users` row, no configured `mirror.model` row | snapshot held in cache, `changed: false` |
| identity | no `users` row, `mirror.model` row exists | held + `IdentitySnapshotApplied` event, `changed: true` |
| identity | `users` row, stored version ≥ pushed | kept, `changed: false` |
| identity | `users` row, address owned by another row | held in cache, `changed: false` (no unique violation) |
| identity | `users` row, newer version | `forceFill` write + event, `changed: true` |
| entitlement | row, stored version ≥ pushed | kept, `changed: false` |
| entitlement | absent or older | `updateOrInsert` + cache forget + event, `changed: true` |

A held snapshot is claimed by the login path (`claimPending()`): the hub keyed it
by `external_id`, the person signs in here with the address both databases know,
and the claim is the only place `users.external_id` is written from the hub's
value. A second local row never claims an already-linked identity — it answers
`false` instead of relying on `users_external_id_unique` to throw mid-request.

## SPA read surface

`GET /api/v1/core-hub/entitlement` (route name `api.v1.core_hub.entitlement.show`,
in `routes/api/v1/client.php`) is the browser half:

- `auth:api` — a JWT or the `__Host-spa_jwt` cookie, through the SPA perimeter.
- `product` defaults to `core_hub.hub.product`; a missing external id or product
  `404`s with `api/common.core_hub_mirror_empty`.
- `withFallback()` asks the hub, and on `HubUnreachable` (or no client at all)
  answers from the mirror. Both-empty is a `404`, never a `500`.
- `X-Hub-Stale: 1` marks a mirror answer; `X-Hub-Unconfigured: 1` marks an install
  with no hub wired. The SPA renders its warning from the first header.

## Test inventory

| Path | Covers |
|---|---|
| `tests/Feature/CoreHub/CoreHubConsumerTest.php` | unsigned `401`, signed identity push, signed entitlement push, machine surface outside `api/v1`, kernel ships the contract, registry empty until bound |
| `tests/Feature/CoreHub/IdentityLocalRepositoryTest.php` | held-until-login, claim, supersede, address collision, second-row refusal |
| `tests/Feature/CoreHub/Concerns/FakeCoreHubClient.php` | the local stand-in for the client contract (the package's own copy is `export-ignore`d from the tag) |
| `vendor/silverspoonmedia/platform/tests/CoreHub/**` | kernel unit/feature coverage, run in the monolith's own suite |

`tests/bootstrap.php` blanks every `CORE_HUB_*` value, so the suite exercises the
unconfigured wiring: a developer's `.env` pointing at a live hub cannot flip a
"no hub" assertion.

## What this install must not do

- Carry a consumer registry, an outbox or `core-hub:flush`. Those are the hub's
  (`core-hub-backend`).
- Mount the machine surface through `packageApiRoutePaths()`: that loader's group
  carries the browser middleware, and a hub push would fail there.
- Let the hub run `jwt`/login for an end user. The hub is not an IdP; this install
  keeps its own `users`, session and `__Host-spa_jwt` cookie.
