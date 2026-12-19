<?php

namespace Tests\Feature\Console;

use App\Support\EnvironmentMutationGuard;
use App\Support\EnvironmentProfileManager;
use Tests\TestCase;

class EnvInstallCommandTest extends TestCase
{
    public function test_install_requires_guard_support_and_forwards_explicit_reset_only(): void
    {
        $profiles = $this->mock(EnvironmentProfileManager::class);
        if (! method_exists(EnvironmentMutationGuard::class, 'locked')) {
            $profiles->shouldNotReceive('installFromTemplate');
            $this->artisan('env:install', ['profile' => 'local', '--force' => true])
                ->expectsOutputToContain('silverspoonmedia/platform')->assertFailed();

            return;
        }

        $profiles->shouldReceive('isValidProfile')->with('local')->andReturnTrue();
        $profiles->shouldReceive('installFromTemplate')->once()->with('local', false, true)
            ->andThrow(new \RuntimeException('private-value'));
        $this->artisan('env:install', ['profile' => 'local', '--force' => true, '--no-interaction' => true])
            ->doesntExpectOutputToContain('private-value')->assertFailed();
    }
}
