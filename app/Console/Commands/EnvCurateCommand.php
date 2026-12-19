<?php

namespace App\Console\Commands;

use App\Support\EnvironmentCurator;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

#[AsCommand(name: 'env:curate')]
class EnvCurateCommand extends Command
{
    protected $signature = 'env:curate
        {--dry-run : Validate and preview without writing}
        {--layout : Reorder complete assignments to match template key order}
        {--sync-snapshot : Sync the active profile snapshot}
        {--replace-snapshot : Allow --sync-snapshot to overwrite a divergent snapshot}
        {--force-past-backup : Proceed even if a pending backup exists}';

    protected $description = 'Append missing profile defaults without rewriting existing assignments';

    public function __construct(private readonly EnvironmentCurator $curator)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        try {
            $result = $this->curator->curate(
                dryRun: $dryRun,
                syncSnapshot: (bool) $this->option('sync-snapshot'),
                forcePastBackup: (bool) $this->option('force-past-backup'),
                layout: (bool) $this->option('layout'),
                replaceSnapshot: (bool) $this->option('replace-snapshot'),
            );
        } catch (Throwable $error) {
            $this->error(match ($error->getMessage()) {
                EnvironmentCurator::SNAPSHOT_CONFLICT, EnvironmentCurator::UNSAFE_LAYOUT,
                '--replace-snapshot requires --sync-snapshot.', 'Duplicate environment assignment.',
                'Invalid or unsupported environment syntax.' => $error->getMessage(),
                default => 'Curation failed. Check profile, file access and pending backups.',
            });

            return self::FAILURE;
        }

        $this->line('Keys added from template: '.count($result['added_keys']));
        $this->line('Orphan keys preserved: '.count($result['orphan_keys']));
        if ($dryRun) {
            foreach (($result['added_lines'] ?? []) as $key => $line) {
                $this->line("  + {$key} (line {$line})");
            }
            foreach (($result['orphan_lines'] ?? []) as $key => $line) {
                $this->line("  ~ {$key} (line {$line})");
            }
        }
        $this->line('Lines: '.$result['lines_before'].' → '.$result['lines_after']);
        $this->line('Active environment: '.($result['changed'] ? 'changed' : 'unchanged'));
        if ($this->option('sync-snapshot')) {
            $this->line('Profile snapshot: '.($result['snapshot_changed'] ? 'changed' : 'unchanged'));
        }
        if ($dryRun) {
            $this->warn('Dry run — no files were modified. Run without --dry-run to apply.');
        }

        return self::SUCCESS;
    }
}
