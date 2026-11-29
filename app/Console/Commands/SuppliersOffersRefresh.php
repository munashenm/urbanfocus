<?php

namespace App\Console\Commands;

use App\Services\AstrumApi;
use App\Services\Suppliers\SupplierSources;
use App\Support\MultiSupplier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Refresh cost / stock / feed time on product_supplier_offers from the feeds the
 * supplier syncs already downloaded to this server (local files only; no downloads),
 * plus Astrum's API when --astrum-api is given. Never touches products.
 *
 * Feed time = when the sync downloaded the feed (or Pinnacle's newest LastUpdated),
 * so a feed that stops updating ages out of the 24-hour freshness window by itself.
 * A linked code missing from a readable feed is recorded as stock 0 at that feed time.
 */
class SuppliersOffersRefresh extends Command
{
    protected $signature = 'suppliers:offers-refresh
        {--dry-run : Count changes without writing}
        {--astrum-api : Read Astrum cost + stock from the API (read-only)}';

    protected $description = 'Refresh per-supplier offers (cost, stock, feed time) from cached supplier feeds';

    public function handle(SupplierSources $sources): int
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(0);
        if (! MultiSupplier::tableReady()) {
            $this->error('product_supplier_offers table missing; run migrations first.');

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        $astrum = (bool) $this->option('astrum-api');
        $stats = [];
        foreach ($sources->configs() as $key => $cfg) {
            $src = $sources->load($key, $cfg, $astrum);
            $s = ['offers' => 0, 'found' => 0, 'missing_set_0' => 0, 'updated' => 0, 'skipped_no_data' => 0];
            $offers = DB::table('product_supplier_offers')->where('supplier', $key)
                ->join('products', 'products.id', '=', 'product_supplier_offers.product_id')
                ->get(['product_supplier_offers.*', 'products.sku as our_sku']);
            $s['offers'] = $offers->count();
            if ($s['offers'] === 0) {
                $stats[$key] = $s;

                continue;
            }
            if ($src['rows']['exact'] === [] || $src['updated_at'] === null) {
                $s['skipped_no_data'] = $s['offers'];
                $stats[$key] = $s;

                continue;
            }

            $astrumStock = null;
            if ($key === 'astrum') {
                $codes = $offers->map(fn ($o) => $o->supplier_sku ?: $o->our_sku)->filter()->unique()->values()->all();
                $res = (new AstrumApi)->stockFor($codes);
                if (! $res['ok']) {
                    $this->warn('astrum: stock API unavailable; Astrum offers not refreshed.');
                    $s['skipped_no_data'] = $s['offers'];
                    $stats[$key] = $s;

                    continue;
                }
                $astrumStock = [];
                foreach ($res['by_sku'] as $sku => $row) {
                    $astrumStock[strtoupper(trim((string) $sku))] = (int) $row['qty'];
                }
            }

            $feedTime = date('Y-m-d H:i:s', $src['updated_at']);
            foreach ($offers as $o) {
                $code = strtoupper(trim((string) ($o->supplier_sku ?: $o->our_sku)));
                $row = $src['rows']['exact'][$code] ?? null;
                if ($row === null) {
                    $n = SupplierSources::norm($code);
                    $row = is_array($src['rows']['norm'][$n] ?? null) ? $src['rows']['norm'][$n] : null;
                }
                if ($row !== null) {
                    $s['found']++;
                    $stock = $astrumStock !== null ? ($astrumStock[strtoupper($row['code'])] ?? 0) : $row['stock'];
                    $upd = ['cost_excl' => $row['cost'], 'stock_qty' => $stock, 'feed_updated_at' => $feedTime];
                } else {
                    $s['missing_set_0']++;
                    $upd = ['stock_qty' => 0, 'feed_updated_at' => $feedTime];
                }
                $changed = false;
                foreach ($upd as $k => $v) {
                    if ((string) $o->{$k} !== (string) $v && ! (is_numeric($o->{$k}) && is_numeric($v) && abs((float) $o->{$k} - (float) $v) < 0.005)) {
                        $changed = true;
                    }
                }
                if ($changed) {
                    $s['updated']++;
                    if (! $dry) {
                        DB::table('product_supplier_offers')->where('id', $o->id)->update($upd + ['updated_at' => now()]);
                    }
                }
            }
            $stats[$key] = $s;
        }
        $line = ($dry ? '[DRY RUN] ' : '').'suppliers:offers-refresh '.json_encode($stats);
        $this->info($line);
        @file_put_contents(storage_path('logs/suppliers_offers.log'), date('c').' '.$line."\n", FILE_APPEND);

        return self::SUCCESS;
    }
}
