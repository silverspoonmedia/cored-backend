<?php

namespace App\Support\CoreHub;

use App\Domain\Identity\Models\User;
use App\Support\CoreHub\Contracts\CoreHubReceiver;
use App\Support\CoreHub\Exceptions\HubUnreachable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/**
 * The consumer's half of the hub contract: a local mirror plus the writer.
 *
 * A consumer keeps its own `users` row (its own JWT, its own session) and the
 * hub keeps the canonical record. Nothing is joined across the two databases, so
 * the only value they share is `users.external_id` — the hub's UUID — together
 * with the version of the last snapshot applied to it.
 *
 * Two directions, one class on purpose:
 *
 * - {@see applyIdentity()} / {@see applyEntitlement()} are the receiver side: the
 *   hub outbox calls them through `CoreHubReceiver`, so a retried push rewrites
 *   nothing until its `version` is newer than the stored one.
 * - {@see withFallback()} is the reader side: ask the hub, and when the hub cannot
 *   be reached answer from the mirror and say the answer is stale. A hub outage
 *   degrades a consumer, it never takes it down.
 *
 * Identity columns live on `users` (identity is one table per install); the paid
 * layer lives in `core_hub_entitlements`, which this install owns — the kernel
 * ships no migration for it.
 */
final class IdentityLocalRepository implements CoreHubReceiver
{
    public const ENTITLEMENT_TABLE = 'core_hub_entitlements';

    public const CACHE_PREFIX = 'core_hub_entitlement:';

    /** @var list<string> */
    public const IDENTITY_COLUMNS = ['external_id', 'identity_version', 'identity_snapshot', 'identity_synced_at'];

    public function __construct(
        private readonly ?Contracts\CoreHubClient $client = null,
    ) {}

    /**
     * Resolve one person for one product, hub first and mirror second.
     *
     * @param  callable(Contracts\CoreHubClient): array<string, mixed>  $read
     * @param  callable(): (array<string, mixed>|null)  $fallback
     * @return array{data: array<string, mixed>|null, stale: bool}
     *
     * @throws HubUnreachable when there is no hub and no mirror to answer with
     */
    public function withFallback(callable $read, callable $fallback): array
    {
        if ($this->client === null || ! $this->client->isConfigured()) {
            $local = $fallback();

            if ($local === null) {
                throw new HubUnreachable('unconfigured');
            }

            return ['data' => $local, 'stale' => true];
        }

        try {
            return ['data' => $read($this->client), 'stale' => false];
        } catch (HubUnreachable) {
            // Nothing was ever published: a 404-shaped answer is honest, an
            // exception would turn a hub outage into a hard failure here.
            return ['data' => $fallback(), 'stale' => true];
        }
    }

    public function applyIdentity(IdentitySnapshot $snapshot): bool
    {
        $user = User::query()->where('external_id', $snapshot->externalId)->first();

        if ($user === null) {
            // A consumer that already stores the link on another host-owned table
            // (the scaffold keeps it on both `users` and `product_analytics`) still
            // records the push instead of answering "nobody here".
            $mirrored = $this->mirrorTable() === null ? 0 : $this->mirrorTable()::query()
                ->where('external_id', $snapshot->externalId)
                ->count();

            if ($mirrored === 0) {
                // The person has not signed in here yet. The hub's record is held
                // until a local row exists (link-on-login) instead of auto-creating
                // a credential-less account in our database.
                Cache::forever($this->pendingKey($snapshot->externalId), $snapshot->toArray());

                return false;
            }

            Cache::forever($this->pendingKey($snapshot->externalId), $snapshot->toArray());

            Event::dispatch(new Events\IdentitySnapshotApplied($snapshot));

            return true;
        }

        if ((int) $user->getAttribute('identity_version') >= $snapshot->version) {
            return false;
        }

        // Two databases, one person: a local account registered here before the hub
        // knew it carries the same address under a different `users.id`. Writing the
        // hub's address onto ours violates `users_email_unique`, so the row is held
        // for that local account to claim on login instead. (A no-op when the hub's
        // address already belongs to this row, which is the steady state.)
        if ($this->addressTakenByAnotherRow($snapshot->email, (string) $user->getKey())) {
            Cache::forever($this->pendingKey($snapshot->externalId), $snapshot->toArray());

            return false;
        }

        $user->forceFill([
            'email' => $snapshot->email,
            'name' => $snapshot->name,
            'identity_version' => $snapshot->version,
            'identity_snapshot' => $snapshot->toArray(),
            'identity_synced_at' => $snapshot->syncedAt ?? now(),
            'disabled_at' => $snapshot->disabledAt,
        ])->save();

        Cache::forget($this->pendingKey($snapshot->externalId));

        Event::dispatch(new Events\IdentitySnapshotApplied($snapshot));

        return true;
    }

    public function applyEntitlement(Entitlement $entitlement): bool
    {
        $connection = User::query()->getConnection();

        $existing = $connection->table(self::ENTITLEMENT_TABLE)
            ->where('external_id', $entitlement->externalId)
            ->where('product', $entitlement->product)
            ->first();

        if ($existing !== null && (int) $existing->version >= $entitlement->version) {
            return false;
        }

        $connection->table(self::ENTITLEMENT_TABLE)->updateOrInsert(
            ['external_id' => $entitlement->externalId, 'product' => $entitlement->product],
            $this->entitlementRow($entitlement) + ['id' => $existing->id ?? (string) Str::uuid7()],
        );

        Cache::forget(self::CACHE_PREFIX.$entitlement->product.':'.$entitlement->externalId);

        Event::dispatch(new Events\EntitlementChanged($entitlement));

        return true;
    }

    /**
     * The stored paid layer, as published. Never computed here.
     */
    public function mirrorEntitlement(string $externalId, string $product): ?Entitlement
    {
        $cacheKey = self::CACHE_PREFIX.$product.':'.$externalId;

        $row = Cache::remember($cacheKey, now()->addSeconds((int) config('core_hub.mirror.cache_seconds', 300)), function () use ($externalId, $product): ?object {
            return User::query()->getConnection()->table(self::ENTITLEMENT_TABLE)
                ->where('external_id', $externalId)
                ->where('product', $product)
                ->first();
        });

        return $row === null ? null : $this->entitlementFromRow($row);
    }

    /**
     * The stored identity snapshot, as published.
     *
     * @return array<string, mixed>|null
     */
    public function mirrorIdentity(string $externalId): ?array
    {
        $user = User::query()->where('external_id', $externalId)->first();

        if ($user !== null && is_array($user->getAttribute('identity_snapshot'))) {
            return (array) $user->getAttribute('identity_snapshot');
        }

        $pending = Cache::get($this->pendingKey($externalId));

        return is_array($pending) ? $pending : null;
    }

    /**
     * A snapshot the hub pushed before this person had a local row. Called by the
     * login path once the row exists, so a push that arrived first is not lost.
     *
     * The account is the hub's by definition, but the {@see User} model has no
     * `external_id` mutator: mass assignment would silently drop the one column
     * that links the two databases. It is written with `forceFill()`, then the
     * snapshot is applied through the same path an HTTP push takes.
     */
    public function claimPending(User $user, string $externalId): bool
    {
        $pending = Cache::get($this->pendingKey($externalId));

        if (! is_array($pending)) {
            return false;
        }

        // The link is unique on purpose: a second local row claiming the same hub
        // identity is a duplicate account, and `users_external_id_unique` would
        // throw mid-request. Refuse it here instead — the caller signs this person
        // in as the account already linked.
        $linked = User::query()->where('external_id', $externalId)->whereKeyNot($user->getKey())->first();

        if ($linked !== null) {
            return false;
        }

        if ((string) $user->getAttribute('external_id') !== $externalId || $user->isDirty()) {
            $user->forceFill(['external_id' => $externalId])->save();
        }

        return $this->applyIdentity(IdentitySnapshot::fromArray($pending));
    }

    /**
     * The local row that owns an address, if any. The login path uses it before
     * `claimPending()`: the hub keyed the held snapshot by its `external_id`, but
     * the person signs in here with the address *both* databases know.
     */
    public function pendingForEmail(string $email): ?string
    {
        $candidate = User::query()->where('email', $email)->first();

        return $candidate === null ? null : $this->linkedExternalId($candidate);
    }

    private function linkedExternalId(User $user): ?string
    {
        $externalId = $user->getAttribute('external_id');

        return is_string($externalId) && $externalId !== '' ? $externalId : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function entitlementRow(Entitlement $entitlement): array
    {
        return [
            'external_id' => $entitlement->externalId,
            'product' => $entitlement->product,
            'code' => $entitlement->code,
            'tier' => $entitlement->tier,
            'status' => $entitlement->status,
            'valid_from' => $entitlement->validFrom,
            'valid_to' => $entitlement->validTo,
            'quantity' => $entitlement->quantity,
            'features' => (string) json_encode($entitlement->features, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'version' => $entitlement->version,
            'synced_at' => $entitlement->syncedAt ?? now(),
        ];
    }

    private function entitlementFromRow(object $row): Entitlement
    {
        $payload = (array) $row;
        $features = $payload['features'] ?? '[]';
        $payload['features'] = is_string($features) ? (array) json_decode($features, true) : (array) $features;

        return Entitlement::fromArray($payload);
    }

    private function pendingKey(string $externalId): string
    {
        return 'core_hub_pending_identity:'.$externalId;
    }

    /**
     * A host-owned table that carries `external_id` besides `users`, if this
     * install published one. The scaffold's shell uses `product_analytics` so
     * `hub:dispatch` has rows to push on a fresh install; a real consumer that
     * links identity to its own records names one in `core_hub.mirror.table`.
     *
     * @return class-string<Model>|null
     */
    private function mirrorTable(): ?string
    {
        $class = (string) config('core_hub.mirror.model', '');

        return $class !== '' && class_exists($class) ? $class : null;
    }

    /**
     * Whether the hub's address already belongs to an account this mirror does not
     * own, so writing it onto our row would violate `users_email_unique`.
     */
    private function addressTakenByAnotherRow(string $email, string $userId): bool
    {
        return User::query()
            ->where('email', $email)
            ->whereKeyNot($userId)
            ->withTrashed()
            ->exists();
    }
}
