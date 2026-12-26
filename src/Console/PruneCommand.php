<?php

declare(strict_types=1);

namespace Pam\Native\LaravelSync\Console;

use Illuminate\Console\Command;
use Pam\Native\LaravelSync\Repositories\SyncRepository;

final class PruneCommand extends Command
{
    protected $signature = 'pam-native-sync:prune
        {--days= : Retention in days (defaults to pam-native-sync.retention_days)}';

    protected $description = 'Delete sync outcomes and superseded changes older than the retention period';

    public function handle(SyncRepository $repository): int
    {
        $option = $this->option('days');
        $days = $option ?? config('pam-native-sync.retention_days');
        if ($option === null && $days === null) {
            $this->components->info('Sync retention is disabled (retention_days is null).');

            return self::SUCCESS;
        }
        if (filter_var($days, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $this->components->error('The sync retention must be a whole number of days, at least 1.');

            return self::INVALID;
        }

        $before = now()->subDays((int) $days);
        $operations = $repository->pruneOperations($before);
        $changes = $repository->pruneSupersededChanges($before);
        $this->components->info(
            "Pruned {$operations} operation outcomes and {$changes} superseded changes older than {$days} days.",
        );

        return self::SUCCESS;
    }
}
