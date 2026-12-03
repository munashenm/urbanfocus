<?php

namespace App\Console\Commands;

use App\Services\QuoteOnlyBackfill;
use Illuminate\Console\Command;

/**
 * Switch the listed no-supplier target-range products to request-a-quote, or undo it.
 * Same code as migration 2026_12_03_000001_quote_only_no_supplier_catalogue, so it can be
 * re-run or rolled back from cron where there is no shell.
 *
 *   php artisan catalog:quote-only                 dry run
 *   php artisan catalog:quote-only --live          apply (writes a backup CSV first)
 *   php artisan catalog:quote-only --rollback      dry run of the restore
 *   php artisan catalog:quote-only --rollback --live [--backup=/path/to/backup.csv]
 */
class QuoteOnlyNoSupplier extends Command
{
    protected $signature = 'catalog:quote-only
        {--live : Persist changes (default is dry-run)}
        {--rollback : Restore the products from the backup CSV}
        {--backup= : Backup CSV to restore (default: newest in storage/app/sale-backups)}';

    protected $description = 'Set the listed no-supplier catalogue products to request-a-quote (or roll that back)';

    public function handle(QuoteOnlyBackfill $backfill): int
    {
        $live = (bool) $this->option('live');

        if ($this->option('rollback')) {
            $result = $backfill->rollback($live, $this->option('backup') ?: null);
            if ($result['backup'] === null || ! is_readable($result['backup'])) {
                $this->error('No backup CSV found.');

                return self::FAILURE;
            }
            $this->info(($live ? 'Restored ' : 'Would restore ').$result['restored'].' product(s), skipped '.$result['skipped'].' from '.$result['backup']);

            return self::SUCCESS;
        }

        $result = $backfill->apply($live);
        $this->info(($live ? 'Switched ' : 'Would switch ').$result['applied'].' product(s) to request-a-quote.');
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
