<?php

namespace App\Console\Commands;

use App\Support\EnvironmentProfileManager;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'env:install')]
class EnvInstallCommand extends Command
{
    protected $signature = 'env:install
        {profile : Profile to install: local, staging, or production}
        {--force : Reset existing .env and target snapshot, retaining a backup}
        {--force-past-backup : Proceed even if a pending backup exists}';

    protected $description = 'Create .env from a profile template (local, staging, or production) and generate secrets';

    public function __construct(
        private readonly EnvironmentProfileManager $profiles,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $profile = strtolower(trim((string) $this->argument('profile')));
        if (! $this->profiles->isValidProfile($profile)) {
            $this->error('Invalid profile. Choose: '.implode(', ', $this->profiles->profiles()).'.');

            return self::FAILURE;
        }

        $force = (bool) $this->option('force');
        if ($force && ! $this->option('no-interaction')
            && ! $this->confirm('Reset .env and the target snapshot, replacing existing secrets and retaining a backup?')) {
            $this->warn('Install cancelled.');

            return self::FAILURE;
        }

        try {
            $this->profiles->installFromTemplate($profile, (bool) $this->option('force-past-backup'), $force);
        } catch (InvalidArgumentException|RuntimeException) {
            $this->error('Install failed. Check APP_ENV, marker, template, snapshot, file access and pending backups.');
            if (! $force) {
                $this->line('Use env:switch to activate an existing profile. Use --force only for an intentional reset.');
            }

            return self::FAILURE;
        }

        $this->info('Copied .env.'.$profile.'.example → .env');
        $this->info('Seeded snapshot → .env.'.$profile);
        $this->info('Active profile → '.$profile);

        $this->callSilent('config:clear');
        $this->line('Configuration cache cleared.');

        $this->newLine();
        $this->line('Next steps:');
        $this->line('  • Set APP_URL, DB_* credentials, and any integration secrets.');
        $this->line('  • For staging/production: configure MAIL_*, PUSHER_*, the S3_* storage keys, HCAPTCHA_*.');
        $this->line('  • Run: php artisan migrate');
        $this->line('  • See docs/platform/environment.md for the full checklist.');

        return self::SUCCESS;
    }
}
