<?php

use App\Services\QuoteOnlyBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Data step: the live "In Stock" target-range products that no supplier backs become
 * request-a-quote (ops/quoteonly1203). Prices are not changed. The previous values are
 * saved to storage/app/sale-backups/quoteonly1203_backup_*.csv and down() restores them.
 *
 * A failure here is logged, not thrown, so it can never block the rest of a deploy;
 * `php artisan catalog:quote-only --live` re-runs it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products') || ! Schema::hasColumn('products', 'specifications')) {
            return;
        }

        try {
            $result = (new QuoteOnlyBackfill)->apply(true);
            Log::info('quoteonly1203 applied', [
                'applied' => $result['applied'],
                'skipped' => $result['skipped'],
                'backup' => $result['backup'],
            ]);
        } catch (Throwable $e) {
            Log::error('quoteonly1203 failed: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        try {
            (new QuoteOnlyBackfill)->rollback(true);
        } catch (Throwable $e) {
            Log::error('quoteonly1203 rollback failed: '.$e->getMessage());
        }
    }
};
