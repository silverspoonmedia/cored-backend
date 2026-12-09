<?php

namespace Tests\Feature\CoreHub;

use App\Domain\Identity\Models\User;
use App\Support\CoreHub\IdentityLocalRepository;
use App\Support\CoreHub\IdentitySnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The consumer's mirror, in its own install.
 *
 * A push that arrives before the person has ever signed in here is *held*, not
 * turned into a credential-less account: the receiver caches the snapshot under
 * the hub's `external_id`. The login path then claims it — and that claim is the
 * only place `users.external_id` is written from the hub's value, because the row
 * was created by this install's own registration and the column is not part of
 * the request.
 */
class IdentityLocalRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private const EXTERNAL_ID = '01a220e7-d529-7c7e-b9f7-53e83cc617f5';

    public function test_a_push_for_an_unknown_person_is_held_until_login(): void
    {
        $repository = new IdentityLocalRepository(null);

        $applied = $repository->applyIdentity($this->snapshot(version: 10, email: 'hub@example.test'));

        $this->assertFalse($applied, 'No local row means the snapshot is held, not applied.');
        $this->assertNull(User::query()->where('external_id', self::EXTERNAL_ID)->first());
        $this->assertSame('hub@example.test', $repository->mirrorIdentity(self::EXTERNAL_ID)['email'] ?? null);
    }

    public function test_login_claim_links_the_local_row_to_the_hub_identity(): void
    {
        $repository = new IdentityLocalRepository(null);
        $repository->applyIdentity($this->snapshot(version: 10, email: 'hub@example.test'));

        // Registered here: the row has no `external_id` until the hub snapshot is
        // claimed, and the model does not mass-assign the column.
        $user = User::query()->create([
            'name' => 'Local Person',
            'email' => 'hub@example.test',
            'password' => bcrypt('secret'),
        ]);

        $this->assertTrue($repository->claimPending($user, self::EXTERNAL_ID));

        $user->refresh();

        $this->assertSame(self::EXTERNAL_ID, (string) $user->getAttribute('external_id'));
        $this->assertSame(10, (int) $user->getAttribute('identity_version'));
        $this->assertSame('hub@example.test', $user->getAttribute('email'));
        // The receiver's `identity_snapshot` column is intentionally not filled by
        // this install: the mirror it reads back is `users` + the pending cache.
        $this->assertNull(Cache::get('core_hub_pending_identity:'.self::EXTERNAL_ID));
    }

    public function test_a_claimed_snapshot_supersedes_the_held_copy(): void
    {
        $repository = new IdentityLocalRepository(null);
        $repository->applyIdentity($this->snapshot(version: 3, email: 'early@example.test'));

        $user = User::query()->create([
            'name' => 'Late Person',
            'email' => 'early@example.test',
            'password' => bcrypt('secret'),
        ]);

        $repository->claimPending($user, self::EXTERNAL_ID);

        // A later push lands on the linked row instead of being held again.
        $this->assertTrue($repository->applyIdentity($this->snapshot(version: 11, email: 'later@example.test')));

        $user->refresh();

        $this->assertSame(11, (int) $user->getAttribute('identity_version'));
        $this->assertSame('later@example.test', $user->getAttribute('email'));
    }

    public function test_a_hub_address_owned_by_another_local_row_is_held_not_written(): void
    {
        $repository = new IdentityLocalRepository(null);

        // This install registered its own account on the same address; the hub's
        // row for that person is a different `users.id`.
        $local = User::query()->create([
            'name' => 'Local Admin',
            'email' => 'admin@example.test',
            'password' => bcrypt('secret'),
        ]);

        $outsider = User::query()->create([
            'name' => 'Hub Row',
            'email' => 'someone-else@example.test',
            'password' => bcrypt('secret'),
        ]);
        $outsider->forceFill(['external_id' => self::EXTERNAL_ID])->save();

        // The push must not throw a unique violation, and must not steal the
        // address from the local account.
        $this->assertFalse($repository->applyIdentity($this->snapshot(version: 12, email: 'admin@example.test')));

        $this->assertSame('admin@example.test', $local->fresh()->getAttribute('email'));
        $this->assertSame('admin@example.test', $repository->mirrorIdentity(self::EXTERNAL_ID)['email'] ?? null);
    }

    public function test_a_second_local_row_never_takes_a_linked_hub_identity(): void
    {
        $repository = new IdentityLocalRepository(null);
        $repository->applyIdentity($this->snapshot(version: 5, email: 'first@example.test'));

        $first = User::query()->create([
            'name' => 'First',
            'email' => 'first@example.test',
            'password' => bcrypt('secret'),
        ]);
        $this->assertTrue($repository->claimPending($first, self::EXTERNAL_ID));

        $second = User::query()->create([
            'name' => 'Second',
            'email' => 'second@example.test',
            'password' => bcrypt('secret'),
        ]);

        // `unique(users.external_id)` would throw mid-request; the claim refuses it.
        $this->assertFalse($repository->claimPending($second, self::EXTERNAL_ID));
        $this->assertNull($second->fresh()->getAttribute('external_id'));
        $this->assertSame(self::EXTERNAL_ID, (string) $first->fresh()->getAttribute('external_id'));
    }

    private function snapshot(int $version, string $email): IdentitySnapshot
    {
        return IdentitySnapshot::fromArray([
            'external_id' => self::EXTERNAL_ID,
            'product' => 'cored',
            'email' => $email,
            'name' => 'Hub Person',
            'roles' => ['Member'],
            'permissions' => [],
            'version' => $version,
        ]);
    }
}
