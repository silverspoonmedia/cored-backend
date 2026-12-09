<?php

namespace Tests\Feature\CoreHub;

use App\Support\CoreHub\Contracts\CoreHubClient;
use App\Support\CoreHub\Contracts\CoreHubReceiver;
use App\Support\CoreHub\CoreHubRegistry;
use App\Support\CoreHub\Entitlement;
use App\Support\CoreHub\HubSignature;
use App\Support\CoreHub\IdentitySnapshot;
use Illuminate\Testing\TestResponse;
use Tests\Feature\CoreHub\Concerns\FakeCoreHubClient;
use Tests\TestCase;

/**
 * The consumer half of the core-hub contract, exercised in a real consumer
 * install: the machine surface closes without a signature, opens with one, and
 * a bound receiver is the only thing that makes a push mean anything.
 *
 * `cored-backend` is one of the two installs that carry this test; the other is
 * the scaffold, so a template regression cannot pass by being green here only.
 */
class CoreHubConsumerTest extends TestCase
{
    private const SECRET = 'consumer-secret';

    private const CONSUMER = 'ledger';

    protected function setUp(): void
    {
        parent::setUp();

        config(['core_hub.inbound.consumers' => [self::CONSUMER => self::SECRET]]);
    }

    public function test_the_internal_surface_does_not_answer_browser_requests(): void
    {
        $this->postJson('/internal/v1/identity/sync', ['external_id' => 'user-1'])
            ->assertStatus(401);
    }

    public function test_a_signed_identity_push_reaches_the_bound_receiver(): void
    {
        $receiver = new ConsumerRecordingReceiver;
        $this->app->instance(CoreHubReceiver::class, $receiver);

        $payload = [
            'external_id' => 'user-1',
            'product' => 'ledger',
            'email' => 'person@example.test',
            'name' => 'Person',
            'roles' => ['Admin'],
            'permissions' => ['view invoice'],
            'version' => 9,
        ];

        $this->sendSigned('/internal/v1/identity/sync', $payload)
            ->assertOk()
            ->assertJsonPath('data.accepted', true);

        $this->assertCount(1, $receiver->identities);
        $this->assertSame('user-1', $receiver->identities[0]->externalId);
        $this->assertSame(9, $receiver->identities[0]->version);
    }

    public function test_a_signed_entitlement_push_reaches_the_bound_receiver(): void
    {
        $receiver = new ConsumerRecordingReceiver;
        $this->app->instance(CoreHubReceiver::class, $receiver);

        $this->sendSigned('/internal/v1/entitlement/change', [
            'external_id' => 'user-1',
            'product' => 'ledger',
            'code' => 'ledger.pro',
            'tier' => 'paid',
            'status' => 'active',
            'features' => ['exports'],
            'version' => 4,
        ])->assertOk()->assertJsonPath('data.accepted', true);

        $this->assertCount(1, $receiver->entitlements);
        $this->assertTrue($receiver->entitlements[0]->isUsable());
        $this->assertSame('ledger.pro', $receiver->entitlements[0]->code);
    }

    public function test_an_unsigned_push_is_refused_before_the_receiver(): void
    {
        $receiver = new ConsumerRecordingReceiver;
        $this->app->instance(CoreHubReceiver::class, $receiver);

        $this->postJson('/internal/v1/entitlement/change', ['external_id' => 'user-1'])
            ->assertStatus(401);

        $this->assertSame([], $receiver->entitlements);
    }

    public function test_the_machine_surface_is_not_reachable_under_the_browser_api(): void
    {
        // The mount sits outside `api/v1` on purpose: a hub holds a shared secret,
        // and the browser group's middleware would reject a legitimate push.
        $this->assertFalse($this->routeExists('internal.v1.identity.sync', 'api/v1'));
        $this->assertTrue($this->routeExists('internal.v1.identity.sync'));
    }

    public function test_the_kernel_ships_the_route_file_and_the_contract(): void
    {
        $path = base_path('vendor/silverspoonmedia/platform/routes/core-hub.php');

        $this->assertFileExists($path);
        $this->assertTrue(interface_exists(CoreHubClient::class));
    }

    public function test_the_registry_starts_without_a_client_until_one_binds(): void
    {
        // `tests/bootstrap.php` blanks `CORE_HUB_*`, so this is the unconfigured
        // install: nothing bound, and a bound-guarded caller answers "no hub".
        $registry = app(CoreHubRegistry::class);

        $this->assertFalse($registry->has());
        $this->assertNull($registry->client());

        $registry->register(FakeCoreHubClient::class);

        $this->assertTrue($registry->has());
        $this->assertSame(FakeCoreHubClient::class, $registry->clientClass());
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function routeExists(string $name, ?string $prefix = null): bool
    {
        foreach (app('router')->getRoutes() as $route) {
            if ($route->getName() !== $name) {
                continue;
            }

            if ($prefix !== null && ! str_starts_with($route->uri(), $prefix.'/')) {
                continue;
            }

            return true;
        }

        return false;
    }

    private function sendSigned(string $path, array $payload): TestResponse
    {
        $body = (string) json_encode($payload);
        $ts = time();

        // Header names as wire literals on purpose: Symfony's `call()` only reads
        // `HTTP_*` keys from `$server`, so a test that reuses the client constant
        // silently sends no signature and proves the 401 branch twice.
        return $this->call(
            'POST',
            $path,
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CORE_HUB_CONSUMER' => self::CONSUMER,
                'HTTP_X_CORE_HUB_TIMESTAMP' => (string) $ts,
                'HTTP_X_CORE_HUB_SIGNATURE' => HubSignature::sign(self::SECRET, $ts, 'POST', $path, $body),
            ],
            $body,
        );
    }
}

class ConsumerRecordingReceiver implements CoreHubReceiver
{
    /** @var list<IdentitySnapshot> */
    public array $identities = [];

    /** @var list<Entitlement> */
    public array $entitlements = [];

    public function applyIdentity(IdentitySnapshot $snapshot): bool
    {
        $this->identities[] = $snapshot;

        return true;
    }

    public function applyEntitlement(Entitlement $entitlement): bool
    {
        $this->entitlements[] = $entitlement;

        return true;
    }
}
