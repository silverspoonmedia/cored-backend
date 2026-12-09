<?php

namespace App\Support\CoreHub\Events;

use App\Support\CoreHub\IdentitySnapshot;

/**
 * The hub pushed a newer identity snapshot and the local mirror accepted it.
 *
 * Not dispatched for a stale replay: a listener that re-sends mail or clears a
 * session must fire once per real change, not once per outbox retry.
 */
final readonly class IdentitySnapshotApplied
{
    public function __construct(public IdentitySnapshot $snapshot) {}
}
