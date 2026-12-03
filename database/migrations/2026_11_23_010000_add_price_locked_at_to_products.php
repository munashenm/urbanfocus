<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Manual price lock (see App\Support\ManualPriceLock). Backfills the SKUs priced by
 * the one-off jobs ops/floorfix1122, ops/compraise1122 and ops/held8_1123 from the
 * committed job CSVs (SKU lists only; no prices are changed here).
 */
return new class extends Migration
{
    private const JOB_CSVS = [
        'ops/floorfix1122/floorfix1122_prices.csv',
        'ops/compraise1122/compraise1122_prices.csv',
        'ops/held8_1123/held8_1123_items.csv',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('products', 'price_locked_at')) {
            Schema::table('products', function (Blueprint $table) {
                $table->timestamp('price_locked_at')->nullable()->after('price');
            });
        }

        $skus = [];
        foreach (self::JOB_CSVS as $rel) {
            $path = base_path($rel);
            if (! is_readable($path)) {
                continue;
            }
            $fh = fopen($path, 'rb');
            $header = array_map(fn ($c) => strtolower(trim((string) $c, " \t\n\r\0\x0B\xEF\xBB\xBF")), fgetcsv($fh) ?: []);
            $i = array_search('sku', $header, true);
            while ($i !== false && ($row = fgetcsv($fh)) !== false) {
                $sku = trim((string) ($row[$i] ?? ''));
                if ($sku !== '') {
                    $skus[$sku] = true;
                }
            }
            fclose($fh);
        }

        // PHP casts numeric string keys (e.g. "910201") to ints. MySQL strict mode then
        // errors with SQLSTATE 22007 if those ints are mixed with alphanumeric SKUs
        // in whereIn('sku', ...). Always bind SKUs as strings.
        $now = now();
        foreach (array_chunk(array_map('strval', array_keys($skus)), 200) as $chunk) {
            DB::table('products')->whereIn('sku', $chunk)->whereNull('price_locked_at')
                ->update(['price_locked_at' => $now]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'price_locked_at')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('price_locked_at');
            });
        }
    }
};
