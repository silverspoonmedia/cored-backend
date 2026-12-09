<?php

namespace App\Support\CoreHub\Events;

use App\Support\CoreHub\Entitlement;

/**
 * The hub published a newer paid layer for one person and one product.
 *
 * The consumer's only reaction is to invalidate what it cached and re-read the
 * mirror: it never recomputes the answer, because the hub is the only writer of
 * the money math.
 */
final readonly class EntitlementChanged
{
    public function __construct(public Entitlement $entitlement) {}
}
