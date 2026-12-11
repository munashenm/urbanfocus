<?php

namespace App\Support;

use Illuminate\Console\Scheduling\Schedule;

/**
 * Supplier syncs already run from cPanel every 6 hours. Registering them here
 * as well would run each sync twice. The block below stays off unless
 * SCHEDULE_SUPPLIER_SYNCS=true, and only after those cPanel lines are removed.
 *
 * Cadence stays every 6 hours. Syntech's feed cache is documented as staying
 * under 5 downloads/hour, so hourly would also fit that limit, but the live
 * crons are every 6 hours and the feeds are fresh. Do not switch to hourly
 * while the cPanel crons are still installed.
 */
class SupplierSchedule
{
    public static function register(Schedule $schedule): void
    {
        $schedule->command('queue:work --stop-when-empty --max-time=50')
            ->everyMinute()
            ->withoutOverlapping()
            ->name('queue-drain');

        $schedule->command('pricing:run-pending')
            ->everyMinute()
            ->withoutOverlapping()
            ->name('pricing-pending');

        // Not in the cPanel cron list. Runs once a day after the 05:20 catalogue job.
        $schedule->command('merchant:feed-check --rebuild')
            ->dailyAt('05:40')
            ->timezone('Africa/Johannesburg')
            ->withoutOverlapping()
            ->name('merchant-feed-rebuild');

        if (! (bool) config('suppliers.schedule_syncs', false)) {
            return;
        }

        $schedule->command('syntech:sync --missing-oos')->cron('25 */6 * * *')->withoutOverlapping()->runInBackground();
        $schedule->command('esquire:sync')->cron('45 */6 * * *')->withoutOverlapping()->runInBackground();
        $schedule->command('pinnacle:sync')->cron('35 */6 * * *')->withoutOverlapping()->runInBackground();
        $schedule->command('astrum:sync')->cron('10 */6 * * *')->withoutOverlapping()->runInBackground();
        $schedule->command('miro:sync')->cron('55 */6 * * *')->withoutOverlapping()->runInBackground();
    }
}
