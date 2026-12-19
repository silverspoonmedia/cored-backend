<?php

namespace Tests\Feature\Console;

use App\Support\EnvironmentMutationGuard;
use App\Support\EnvironmentProfileManager;
use Tests\TestCase;

class EnvSwitchCommandTest extends TestCase
{
    public function test_switch_requires_guard_support_and_sanitizes_failures(): void
    {
        $profiles = $this->mock(EnvironmentProfileManager::class);
        if (! method_exists(EnvironmentMutationGuard::class, 'locked')) {
            $profiles->shouldNotReceive('activateProfile');
            $this->artisan('env:switch', ['profile' => 'local'])
                ->expectsOutputToContain('silverspoonmedia/platform')->assertFailed();

            return;
        }

        $profiles->shouldReceive('activateProfile')->once()->with('local', false)
            ->andThrow(new \RuntimeException('private-value'));
        $this->artisan('env:switch', ['profile' => 'local'])
            ->doesntExpectOutputToContain('private-value')->assertFailed();
    }
}
