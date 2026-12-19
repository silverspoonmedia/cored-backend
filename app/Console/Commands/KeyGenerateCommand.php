<?php

namespace App\Console\Commands;

use App\Support\EnvironmentKeyWriter;
use App\Support\EnvironmentMutationGuard;
use Illuminate\Console\Command;
use Illuminate\Console\Prohibitable;
use Illuminate\Encryption\Encrypter;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'key:generate')]
class KeyGenerateCommand extends Command
{
    use Prohibitable;

    protected $signature = 'key:generate
                    {--show : Display the key instead of modifying files}
                    {--force : Rotate an existing key and retain it in APP_PREVIOUS_KEYS}
                    {--force-past-backup : Proceed even if a pending backup exists}';

    protected $description = 'Set the application key';

    public function __construct(
        private readonly EnvironmentKeyWriter $keyWriter,
        private readonly EnvironmentMutationGuard $guard,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        if ($this->isProhibited()) {
            return self::FAILURE;
        }

        $cipher = (string) config('app.cipher', 'AES-256-CBC');

        if ($this->option('show')) {
            $key = 'base64:'.base64_encode(Encrypter::generateKey($cipher));
            $this->line('<comment>'.$key.'</comment>');

            return self::SUCCESS;
        }

        $envPath = $this->laravel->environmentFilePath();
        try {
            [$key, $previous] = $this->guard->locked(function () use ($envPath, $cipher): array {
                $current = $this->keyWriter->readAppKey($envPath);
                if ($current !== null && ! $this->option('force')) {
                    throw new RuntimeException('APP_KEY already exists. Use --force to rotate it.');
                }

                return $this->guard->run(
                    'key:generate',
                    fn (): array => [
                        $this->keyWriter->writeAppKey($envPath, $current, $cipher),
                        $this->keyWriter->readPreviousKeys($envPath),
                    ],
                    [$envPath => basename($envPath)],
                    (bool) $this->option('force-past-backup'),
                );
            });
        } catch (RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->laravel['config']['app.key'] = $key;
        $this->laravel['config']['app.previous_keys'] = $previous;
        $this->components->info('Application key set successfully.');

        return self::SUCCESS;
    }
}
