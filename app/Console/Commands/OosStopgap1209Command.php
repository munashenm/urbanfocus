<?php

namespace App\Console\Commands;

use App\Services\OosStopgap1209;
use Illuminate\Console\Command;

/**
 * Mark the listed "In Stock but no supplier has it" products out of stock, or undo it.
 * Same code as migration 2026_12_09_000001_oos_stopgap_unbacked_in_stock, so it can be
 * re-run or rolled back from a one-off cron where there is no shell.
 *
 *   php artisan catalog:oos-stopgap-1209                    dry run
 *   php artisan catalog:oos-stopgap-1209 --live             apply (backup CSV first)
 *   php artisan catalog:oos-stopgap-1209 --rollback         dry run of the restore
 *   php artisan catalog:oos-stopgap-1209 --rollback --live [--backup=/path/to/backup.csv]
 */
class OosStopgap1209Command extends Command
{
    protected $signature = 'catalog:oos-stopgap-1209
        {--live : Persist changes (default is dry-run)}
        {--rollback : Restore the products from the backup CSV}
        {--backup= : Backup CSV to restore (default: newest oos1209_backup_*.csv in storage/app/sale-backups)}';

    protected $description = 'Mark the listed unbacked In-Stock products out of stock (ops/oos1209), or roll that back';

    public function handle(OosStopgap1209 $step): int
    {
        $live = (bool) $this->option('live');

        if ($this->option('rollback')) {
            $result = $step->rollback($live, $this->option('backup') ?: null);
            if ($result['backup'] === null || ! is_readable($result['backup'])) {
                $this->error('No backup CSV found.');

                return self::FAILURE;
            }
            $this->info(($live ? 'Restored ' : 'Would restore ').$result['restored'].' product(s), skipped '.$result['skipped'].' (changed since) from '.$result['backup']);

            return self::SUCCESS;
        }

        $result = $step->apply($live);
        $this->info(($live ? 'Marked ' : 'Would mark ').$result['applied'].' product(s) out of stock.');
        foreach ($result['skipped'] as $reason => $count) {
            $this->line("  skipped {$count}: {$reason}");
        }
        if ($result['backup']) {
            $this->line('Backup: '.$result['backup']);
        }
        if (! $live) {
            $this->comment('Dry run. Re-run with --live to apply.');
        }

        return self::SUCCESS;
    }
}
