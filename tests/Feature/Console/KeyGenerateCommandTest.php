<?php

namespace Tests\Feature\Console;

use App\Support\EnvironmentBackupManager;
use App\Support\EnvironmentMutationGuard;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class KeyGenerateCommandTest extends TestCase
{
    public function test_rotation_requires_force_and_lock_capable_platform(): void
    {
        $root = storage_path('framework/key-test-'.bin2hex(random_bytes(8)));
        File::makeDirectory($root.'/storage', recursive: true);
        try {
            $this->app->useEnvironmentPath($root)->loadEnvironmentFrom('.env');
            $path = $this->app->environmentFilePath();
            $backups = new EnvironmentBackupManager($root.'/storage', $root);
            $this->app->instance(EnvironmentMutationGuard::class, new EnvironmentMutationGuard($backups));
            $raw = random_bytes(32);
            $old = 'base64:'.base64_encode($raw);
            $encrypted = (new Encrypter($raw, 'AES-256-CBC'))->encryptString('synthetic');
            $bytes = "APP_KEY='$old' # active\r\nAPP_PREVIOUS_KEYS=\"\" # retired\r\n";
            File::put($path, $bytes);
            $this->artisan('key:generate --show')->expectsOutputToContain('base64:')->assertSuccessful();
            $this->assertSame($bytes, File::get($path));
            $this->artisan('key:generate')->assertFailed();
            $this->assertSame($bytes, File::get($path));
            if (! method_exists(EnvironmentMutationGuard::class, 'locked')) {
                $this->artisan('key:generate --force')->assertFailed();
                $this->assertSame($bytes, File::get($path));

                return;
            }
            $this->artisan('key:generate --force')->assertSuccessful();
            $new = config('app.key');
            $this->assertNotSame($old, $new);
            $this->assertSame("APP_KEY=\"$new\" # active\r\nAPP_PREVIOUS_KEYS=\"$old\" # retired\r\n", File::get($path));
            $this->assertSame([$old], config('app.previous_keys'));
            $reader = new Encrypter(base64_decode(substr($new, 7), true), 'AES-256-CBC');
            $reader->previousKeys([base64_decode(substr(config('app.previous_keys.0'), 7), true)]);
            $this->assertSame('synthetic', $reader->decryptString($encrypted));
        } finally {
            File::deleteDirectory($root);
        }
    }
}
