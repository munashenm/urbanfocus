<?php

use App\Services\OosStopgap1209;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Data step (ops/oos1209): the listed products that show "In Stock" while no supplier has
 * stock become out of stock (in_stock=0, stock_quantity=0). They stay published, so the
 * product page shows "out of stock" with the Request a quote / Ask for ETA form.
 * Prices are not changed. Previous values go to storage/app/sale-backups/oos1209_backup_*.csv
 * and down() restores them.
 *
 * A failure is logged, not thrown, so it can never block the rest of a deploy;
 * `php artisan catalog:oos-stopgap-1209 --live` re-runs it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        try {
            $result = (new OosStopgap1209)->apply(true);
            Log::info('oos1209 applied', [
                'applied' => $result['applied'],
                'skipped' => $result['skipped'],
                'backup' => $result['backup'],
            ]);
        } catch (Throwable $e) {
            Log::error('oos1209 failed: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        try {
            (new OosStopgap1209)->rollback(true);
        } catch (Throwable $e) {
            Log::error('oos1209 rollback failed: '.$e->getMessage());
        }
    }
};
