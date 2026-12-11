<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Runs a dry-run queued from the admin sync page.
 * The web request only writes a flag file. schedule:run (already every minute
 * on cPanel) picks it up. --fix and --apply are never invoked from here.
 */
class RunPendingPricingChecks extends Command
{
    protected $signature = 'pricing:run-pending';

    protected $description = 'Run a queued prices:loss-check or prices:reprice dry-run';

    public function handle(): int
    {
        $dir = storage_path('app/pricing');
        if (! is_dir($dir)) {
            return self::SUCCESS;
        }

        if (is_file($dir.'/pending_loss_check')) {
            @unlink($dir.'/pending_loss_check');
            $this->call('prices:loss-check');
        }

        if (is_file($dir.'/pending_reprice')) {
            @unlink($dir.'/pending_reprice');
            $this->call('prices:reprice', ['--dry-run' => true]);
        }

        return self::SUCCESS;
    }
}
