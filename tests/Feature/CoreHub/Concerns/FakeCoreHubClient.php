<?php

namespace Tests\Feature\CoreHub\Concerns;

use App\Support\CoreHub\Contracts\CoreHubClient;
use App\Support\CoreHub\Entitlement;
use App\Support\CoreHub\IdentityRef;
use App\Support\CoreHub\IdentitySnapshot;

/**
 * A client with fixed answers and no HTTP.
 *
 * A consumer test may not import the package's own fixture — `export-ignore`
 * drops `packages/platform/tests/` from the tag, so that class does not exist in
 * this install. This copy is the same contract with the same defaults.
 */
class FakeCoreHubClient implements CoreHubClient
{
    public function __construct(
        public bool $configured = true,
        public ?IdentitySnapshot $identity = null,
        public ?Entitlement $entitlement = null,
    ) {}

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function identity(IdentityRef $ref): ?IdentitySnapshot
    {
        return $this->identity;
    }

    public function entitlement(IdentityRef $ref): Entitlement
    {
        return $this->entitlement ?? Entitlement::none($ref->externalId, $ref->product);
    }

    public function gatewayCredentials(IdentityRef $ref): ?array
    {
        return null;
    }
}
