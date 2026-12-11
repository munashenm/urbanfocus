<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\BlackFridaySpecialService;
use App\Services\Suppliers\MultiSupplierResolver;
use App\Support\CatalogCache;
use App\Support\ManualPriceLock;
use App\Support\MultiSupplier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-supplier rule for products with offers from 2+ suppliers (see MultiSupplierResolver).
 *
 *   php artisan suppliers:resolve            # dry run (default): CSV of what would change
 *   php artisan suppliers:resolve --apply    # only when MULTI_SUPPLIER_ENABLED=true
 *   php artisan suppliers:resolve --rollback=storage/app/sale-backups/multisupplier-before-<stamp>.jsonl
 *
 * Report (INTERNAL, has costs and supplier names): storage/app/reports/multisupplier-<stamp>.csv
 */
class SuppliersResolve extends Command
{
    protected $signature = 'suppliers:resolve
        {--apply : Write changes (requires MULTI_SUPPLIER_ENABLED=true)}
        {--rollback= : Restore price/cost/stock from an earlier backup JSONL}
        {--stamp= : Fixed file stamp (tests)}';

    protected $description = 'Report (default) or apply the cheapest-fresh-in-stock supplier rule for multi-supplier products';

    public function handle(MultiSupplierResolver $resolver, BlackFridaySpecialService $bf): int
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(0);
        if ($this->option('rollback')) {
            return $this->rollback((string) $this->option('rollback'));
        }
        if (! MultiSupplier::tableReady()) {
            $this->error('product_supplier_offers table missing; run migrations first.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        if ($apply && ! MultiSupplier::enabled()) {
            $this->error('MULTI_SUPPLIER_ENABLED is off; refusing to apply. The dry-run report is still available without --apply.');

            return self::FAILURE;
        }
        $stamp = $this->option('stamp') ?: date('Ymd-His');
        $configs = (array) config('suppliers.sources');
        $multi = (array) config('suppliers.multi');
        $now = now();

        $ids = DB::table('product_supplier_offers')->select('product_id')->groupBy('product_id')
            ->havingRaw('COUNT(DISTINCT supplier) >= 2')->pluck('product_id')->all();

        $cols = array_merge(['id', 'sku', 'supplier_sku', 'model_number', 'source_external_id', 'price', 'sale_price', 'cost_price',
            'stock_quantity', 'in_stock'], ManualPriceLock::selectColumns());
        $hasSupplierCost = Schema::hasColumn('products', 'supplier_cost_price');
        $plans = [];
        $stats = ['multi_products' => count($ids), 'black_friday' => 0, 'price_up' => 0, 'price_down' => 0, 'cost_changed' => 0,
            'to_in_stock' => 0, 'to_oos' => 0, 'qty_changed' => 0, 'conflicts' => 0, 'held_big_change' => 0, 'manual_lock_kept' => 0, 'raise_only_kept' => 0, 'unchanged' => 0];

        foreach (array_chunk($ids, 300) as $chunk) {
            $offers = DB::table('product_supplier_offers')->whereIn('product_id', $chunk)->get()->groupBy('product_id');
            foreach (Product::whereIn('id', $chunk)->get($cols) as $p) {
                $os = ($offers[$p->id] ?? collect())->map(fn ($o) => [
                    'supplier' => $o->supplier, 'cost_excl' => $o->cost_excl !== null ? (float) $o->cost_excl : null,
                    'stock_qty' => $o->stock_qty !== null ? (int) $o->stock_qty : null, 'feed_updated_at' => $o->feed_updated_at,
                ])->values()->all();
                $r = $resolver->resolve($p, $os, $now, $bf->isActiveOfferItem($p), $configs, $multi);
                $upd = [];
                if ($r['skip'] === 'black_friday') {
                    $stats['black_friday']++;
                } else {
                    if (abs($r['new_price'] - (float) $p->price) >= 0.01) {
                        $upd['price'] = $r['new_price'];
                        $stats[$r['new_price'] > (float) $p->price ? 'price_up' : 'price_down']++;
                    }
                    if ($r['effective_cost'] !== null && ! str_starts_with($r['price_note'], 'conflict')
                        && abs($r['effective_cost'] - (float) $p->cost_price) >= 0.01) {
                        $upd['cost_price'] = $r['effective_cost'];
                        if ($hasSupplierCost) {
                            $upd['supplier_cost_price'] = $r['effective_cost'];
                        }
                        $stats['cost_changed']++;
                    }
                    if ($r['new_in_stock'] !== (bool) $p->in_stock) {
                        $stats[$r['new_in_stock'] ? 'to_in_stock' : 'to_oos']++;
                    }
                    if ($r['new_in_stock'] !== (bool) $p->in_stock || $r['new_stock_qty'] !== (int) $p->stock_quantity) {
                        $upd['in_stock'] = $r['new_in_stock'];
                        $upd['stock_quantity'] = $r['new_stock_qty'];
                        $upd['manage_stock'] = true;
                        $stats['qty_changed']++;
                    }
                    if (str_starts_with($r['price_note'], 'conflict')) {
                        $stats['conflicts']++;
                    } elseif (isset($stats[$r['price_note']])) {
                        $stats[$r['price_note']]++;
                    }
                    if ($upd === []) {
                        $stats['unchanged']++;
                    }
                }
                $plans[] = ['p' => $p, 'r' => $r, 'upd' => $upd, 'offers' => $os];
            }
        }

        $csv = $this->writeReport($stamp, $plans);
        $line = ($apply ? '' : '[DRY RUN] ').'suppliers:resolve '.json_encode($stats);
        $this->info($line);
        $this->line('report: '.$csv);

        if (! $apply) {
            return self::SUCCESS;
        }
        $inStockNow = count(array_filter($plans, fn ($x) => (bool) $x['p']->in_stock));
        if ($inStockNow > 20 && $stats['to_oos'] / $inStockNow > 0.30) {
            $this->error('More than 30% of in-stock multi-supplier products would go out of stock; safety stop, nothing written.');

            return self::FAILURE;
        }

        $dir = config('suppliers.multi.backup_dir');
        @mkdir($dir, 0775, true);
        $backup = "$dir/multisupplier-before-$stamp.jsonl";
        $bf = fopen($backup, 'wb');
        $n = 0;
        foreach ($plans as $x) {
            if ($x['upd'] === []) {
                continue;
            }
            $p = $x['p'];
            fwrite($bf, json_encode(['id' => $p->id, 'sku' => $p->sku, 'price' => (float) $p->price, 'cost_price' => $p->cost_price,
                'stock_quantity' => (int) $p->stock_quantity, 'in_stock' => (bool) $p->in_stock])."\n");
            $upd = $x['upd'];
            if (Schema::hasColumn('products', 'last_synced_at')) {
                $upd['last_synced_at'] = now();
            }
            Product::whereKey($p->id)->update($upd); // no model events / side effects
            $n++;
        }
        fclose($bf);
        if ($n > 0) {
            CatalogCache::forgetAfterSync();
        }
        $this->info("Applied $n product updates. backup: $backup");

        return self::SUCCESS;
    }

    private function writeReport(string $stamp, array $plans): string
    {
        $dir = config('suppliers.multi.report_dir');
        @mkdir($dir, 0775, true);
        $csv = "$dir/multisupplier-$stamp.csv";
        $fh = fopen($csv, 'wb');
        fputcsv($fh, ['product_id', 'sku', 'skip', 'offers', 'fresh', 'counting', 'preferred_supplier', 'effective_cost_excl',
            'cost_now', 'cost_new', 'price_now', 'target_price', 'price_new', 'price_note', 'locked', 'in_stock_now', 'in_stock_new',
            'qty_now', 'qty_new', 'stock_note', 'offer_detail']);
        foreach ($plans as $x) {
            $p = $x['p'];
            $r = $x['r'];
            $detail = implode(' | ', array_map(fn ($o) => sprintf('%s cost=%s qty=%s at=%s', $o['supplier'],
                $o['cost_excl'] ?? '-', $o['stock_qty'] ?? '-', $o['feed_updated_at'] ?? '-'), $x['offers']));
            fputcsv($fh, [$p->id, $p->sku, $r['skip'] ?? '', $r['offers'], $r['fresh'], $r['counting'], $r['preferred_supplier'] ?? '',
                $r['effective_cost'] ?? '', $p->cost_price, $x['upd']['cost_price'] ?? $p->cost_price, (float) $p->price,
                $r['target_price'] ?? '', $x['upd']['price'] ?? (float) $p->price, $r['price_note'], ManualPriceLock::isLocked($p) ? 'yes' : '',
                (int) (bool) $p->in_stock, (int) ($x['upd']['in_stock'] ?? (bool) $p->in_stock), (int) $p->stock_quantity,
                $x['upd']['stock_quantity'] ?? (int) $p->stock_quantity, $r['stock_note'], $detail]);
        }
        fclose($fh);

        return $csv;
    }

    private function rollback(string $file): int
    {
        $path = str_starts_with($file, '/') ? $file : base_path($file);
        if (! is_readable($path)) {
            $this->error('Backup JSONL not found.');

            return self::FAILURE;
        }
        $n = 0;
        foreach (file($path, FILE_IGNORE_NEW_LINES) as $l) {
            $j = json_decode($l, true);
            if (! $j) {
                continue;
            }
            $upd = ['price' => $j['price'], 'cost_price' => $j['cost_price'], 'stock_quantity' => $j['stock_quantity'], 'in_stock' => $j['in_stock']];
            $n += Product::whereKey($j['id'])->update($upd);
        }
        $this->info("Restored $n products.");

        return self::SUCCESS;
    }
}
