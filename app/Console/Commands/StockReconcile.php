<?php

namespace App\Console\Commands;

use App\Services\Suppliers\StockReconciler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Catalogue stock reconciler (see App\Services\Suppliers\StockReconciler).
 * Dry run by default: writes an internal report and changes nothing.
 *
 *   php artisan stock:reconcile                        dry run + report (storage/app/reports)
 *   php artisan stock:reconcile --astrum-api           also read Astrum stock from the API (read-only)
 *   php artisan stock:reconcile --live                 flip in-stock products no fresh supplier has to out of stock
 *   php artisan stock:reconcile --live --restock       also put products a fresh supplier has back in stock
 *   php artisan stock:reconcile --rollback=storage/app/sale-backups/stock-reconcile-before-<stamp>.jsonl [--live]
 *
 * Never deletes or unpublishes, never changes prices. Unverified products (no supplier data on this
 * server) are reported only.
 */
class StockReconcile extends Command
{
    protected $signature = 'stock:reconcile
        {--live : Write the changes (default is a dry run)}
        {--restock : With --live, also set products a fresh supplier shows in stock back to in stock}
        {--astrum-api : Read Astrum stock from the API (read-only)}
        {--rollback= : Restore from a stock-reconcile-before-*.jsonl backup (dry run unless --live)}
        {--max-rows= : Safety cap on products flipped out of stock in one run (default config)}
        {--stamp= : Fixed file stamp (tests)}';

    protected $description = 'Reconcile site stock with supplier data (dry run by default; never deletes, unpublishes or reprices)';

    public function handle(StockReconciler $reconciler): int
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(0);
        $live = (bool) $this->option('live');

        if ($file = $this->option('rollback')) {
            $path = str_starts_with($file, '/') ? $file : base_path($file);
            if (! is_readable($path)) {
                $this->error('Backup not found.');

                return self::FAILURE;
            }
            $r = $reconciler->rollback($path, $live);
            $this->info(($live ? 'Restored ' : 'Would restore ').$r['restored'].' product(s); skipped '.$r['skipped'].' changed since.');

            return self::SUCCESS;
        }

        $stamp = $this->option('stamp') ?: date('Ymd-His');
        $plan = $reconciler->plan(null, (bool) $this->option('astrum-api'));
        $report = $reconciler->writeReport($plan, rtrim((string) config('suppliers.multi.report_dir', storage_path('app/reports')), '/')."/stock-reconcile-$stamp.csv");
        foreach ($plan['notes'] as $key => $n) {
            $this->line("  $key: ".implode('; ', $n));
        }
        $line = ($live ? '' : '[DRY RUN] ').'stock:reconcile '.json_encode($plan['stats']);
        $this->info($line);
        $this->line('report (internal): '.$report);

        if ($live) {
            $max = $this->option('max-rows') !== null ? (int) $this->option('max-rows') : null;
            $res = $reconciler->apply($plan, (bool) $this->option('restock'), null, $stamp, null, $max);
            if ($res['aborted']) {
                $this->error($res['aborted']);
                @file_put_contents(storage_path('logs/stock_reconcile.log'), date('c').' ABORTED '.$res['aborted']."\n", FILE_APPEND);

                return self::FAILURE;
            }
            $this->info("Out of stock: {$res['applied']}; back in stock: {$res['restocked']}".($res['backup'] ? "; backup: {$res['backup']}" : ''));
            $line .= ' applied='.$res['applied'].' restocked='.$res['restocked'];
        } else {
            $this->comment('Dry run. Nothing written. Review the report, then re-run with --live.');
        }
        Log::info($line);
        @file_put_contents(storage_path('logs/stock_reconcile.log'), date('c').' '.$line."\n", FILE_APPEND);

        return self::SUCCESS;
    }
}
