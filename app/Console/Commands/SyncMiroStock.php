<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\PriceFloor;
use App\Support\CatalogCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Stock-only import for MiRO from a CSV dropped in storage/app/miro/.
 * Does not download or scrape anything. Price is not changed unless the file
 * includes an ex-VAT cost and the current sell price is under the no-loss floor.
 * A raise bigger than the safety cap is held. A price is never lowered.
 */
class SyncMiroStock extends Command
{
    protected $signature = 'miro:sync
        {--dry-run : Report changes without writing}
        {--file= : CSV path (default: newest CSV in storage/app/miro)}';

    protected $description = 'Stock-only sync from a MiRO CSV pricelist in storage/app/miro';

    public function handle(PriceFloor $floor): int
    {
        $cfg = config('miro');
        $dir = $cfg['storage_dir'];
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $file = trim((string) $this->option('file'));
        if ($file === '') {
            $file = $this->newestCsv($dir) ?? '';
        }
        if ($file === '' || ! is_file($file)) {
            return $this->stop('No CSV in storage/app/miro/. Drop a pricelist file there. Nothing was downloaded.');
        }

        $ageH = (time() - filemtime($file)) / 3600;
        if ($ageH > $cfg['max_file_age_hours']) {
            return $this->stop(sprintf('Pricelist is %.0f h old (max %d h); safety stop.', $ageH, $cfg['max_file_age_hours']));
        }

        $feed = $this->parse($file);
        if (count($feed) < $cfg['min_rows']) {
            return $this->stop('Pricelist has no usable rows; safety stop.');
        }

        $products = $this->products($feed, (string) $cfg['supplier_name']);
        if ($products->isEmpty()) {
            return $this->stop('No matching MiRO products on the site.');
        }

        $dry = (bool) $this->option('dry-run');
        $hasSynced = Schema::hasColumn('products', 'last_synced_at');
        $hasSupplierCost = Schema::hasColumn('products', 'supplier_cost_price');
        $s = [
            'file_rows' => count($feed),
            'matched' => $products->count(),
            'updated' => 0,
            'stock_changed' => 0,
            'to_oos' => 0,
            'price_raised' => 0,
            'price_held' => 0,
            'missing' => 0,
            'feed_age_h' => round($ageH, 1),
        ];

        $plans = [];
        foreach ($products as $product) {
            $key = $this->norm($product->sku);
            $row = $feed[$key] ?? null;
            $upd = [];
            if ($row === null) {
                $s['missing']++;
                if ($cfg['missing_oos'] && ($product->in_stock || (int) $product->stock_quantity > 0)) {
                    $upd = ['stock_quantity' => 0, 'in_stock' => false];
                    $s['to_oos']++;
                }
            } else {
                $qty = $row['qty'];
                $in = $qty > 0;
                if ((int) $product->stock_quantity !== $qty || (bool) $product->in_stock !== $in) {
                    $upd['stock_quantity'] = $qty;
                    $upd['in_stock'] = $in;
                    $upd['manage_stock'] = true;
                    $s['stock_changed']++;
                    if ($product->in_stock && ! $in) {
                        $s['to_oos']++;
                    }
                }
                if ($row['cost'] !== null && $row['cost'] > 0) {
                    $price = $floor->clamp((float) $product->price, $row['cost'], (float) $product->price, (string) $product->sku, 'miro:sync');
                    if ($price['clamped']) {
                        $old = (float) $product->price;
                        $big = $old > 0 && ($price['price'] - $old) / $old > $cfg['max_price_change'];
                        if ($big) {
                            $s['price_held']++;
                        } else {
                            $upd['price'] = $price['price'];
                            $upd['cost_price'] = $row['cost'];
                            if ($hasSupplierCost) {
                                $upd['supplier_cost_price'] = $row['cost'];
                            }
                            if ($product->sale_price && (float) $product->sale_price < $price['price']) {
                                $saleFloor = $floor->minimum($row['cost']);
                                if ($saleFloor !== null && (float) $product->sale_price < $saleFloor) {
                                    $upd['sale_price'] = null;
                                }
                            }
                            $s['price_raised']++;
                        }
                    } elseif (abs((float) $product->cost_price - $row['cost']) >= 0.01) {
                        $upd['cost_price'] = $row['cost'];
                        if ($hasSupplierCost) {
                            $upd['supplier_cost_price'] = $row['cost'];
                        }
                    }
                }
            }
            if ($upd !== []) {
                $plans[$product->id] = $upd;
            }
        }

        $inStock = $products->where('in_stock', true)->count();
        if ($inStock > 0 && $cfg['max_oos_fraction'] < $s['to_oos'] / $inStock) {
            return $this->stop(sprintf(
                '%d of %d in-stock MiRO products (%.0f%%) would flip to out of stock (max %.0f%%); safety stop, nothing written.',
                $s['to_oos'],
                $inStock,
                100 * $s['to_oos'] / $inStock,
                100 * $cfg['max_oos_fraction']
            ));
        }

        foreach ($plans as $id => $upd) {
            if ($hasSynced) {
                $upd['last_synced_at'] = now();
            }
            $s['updated']++;
            if (! $dry) {
                Product::whereKey($id)->update($upd);
            }
        }

        if (! $dry && $s['updated'] > 0) {
            CatalogCache::forgetAfterSync();
        }

        $line = ($dry ? '[DRY RUN] ' : '').'MiRO sync: '.json_encode($s);
        $this->info($line);
        Log::info($line);
        file_put_contents($dir.'/last_sync_report.txt', date('c')."\n".$line."\n");
        file_put_contents($dir.'/sync_history.log', date('c').' '.$line."\n", FILE_APPEND);

        return self::SUCCESS;
    }

    /**
     * @return array<string, array{qty: int, cost: ?float, raw: string}>
     */
    public function parse(string $path): array
    {
        $fh = fopen($path, 'r');
        if (! $fh) {
            return [];
        }
        $header = fgetcsv($fh);
        if (! $header) {
            fclose($fh);

            return [];
        }
        $header = array_map(fn ($h) => strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header);
        $skuCol = $this->column($header, ['sku', 'code', 'stockcode', 'productcode', 'product_code']);
        $qtyCol = $this->column($header, ['qty', 'stock', 'available', 'availableqty', 'onhand', 'quantity']);
        $costCol = $this->column($header, ['cost_excl', 'cost_ex_vat', 'cost', 'cost_price', 'price_excl']);
        if ($skuCol === null || $qtyCol === null) {
            fclose($fh);

            return [];
        }

        $out = [];
        while (($row = fgetcsv($fh)) !== false) {
            $rawSku = trim((string) ($row[$skuCol] ?? ''));
            $sku = $this->norm($rawSku);
            if ($sku === '') {
                continue;
            }
            $cost = null;
            if ($costCol !== null) {
                $rawCost = str_replace([',', 'R', ' '], '', (string) ($row[$costCol] ?? ''));
                if ($rawCost !== '' && is_numeric($rawCost) && (float) $rawCost > 0) {
                    $cost = round((float) $rawCost, 2);
                }
            }
            $out[$sku] = [
                'qty' => max(0, (int) floor((float) ($row[$qtyCol] ?? 0))),
                'cost' => $cost,
                'raw' => $rawSku,
            ];
        }
        fclose($fh);

        return $out;
    }

    /**
     * @param  list<string>  $header
     * @param  list<string>  $names
     */
    private function column(array $header, array $names): ?int
    {
        foreach ($names as $name) {
            $index = array_search($name, $header, true);
            if ($index !== false) {
                return (int) $index;
            }
        }

        return null;
    }

    private function newestCsv(string $dir): ?string
    {
        $files = glob($dir.'/*.csv') ?: [];
        if ($files === []) {
            $fallback = $dir.'/pricelist.csv';

            return is_file($fallback) ? $fallback : null;
        }
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));

        return $files[0];
    }

    /**
     * @param  array<string, array{raw?: string}>  $feed
     */
    private function products(array $feed, string $supplierName)
    {
        $raws = array_values(array_filter(array_map(fn ($row) => (string) ($row['raw'] ?? ''), $feed)));

        return Product::query()
            ->where(function ($query) use ($raws, $supplierName) {
                $query->where('supplier_name', $supplierName);
                foreach (array_chunk($raws, 400) as $chunk) {
                    $query->orWhereIn('sku', $chunk);
                }
            })
            ->get(['id', 'sku', 'price', 'sale_price', 'cost_price', 'supplier_cost_price', 'stock_quantity', 'in_stock', 'supplier_name']);
    }

    private function norm(?string $sku): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string) $sku))) ?? '';
    }

    private function stop(string $message): int
    {
        $this->error($message);
        Log::error('MiRO sync: '.$message);
        $dir = config('miro.storage_dir');
        if (is_dir($dir)) {
            file_put_contents($dir.'/last_sync_report.txt', date('c')."\nERROR ".$message."\n");
        }

        return self::FAILURE;
    }
}
