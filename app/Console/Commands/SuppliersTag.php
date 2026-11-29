<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\Suppliers\SupplierSources;
use App\Services\Suppliers\SupplierTagger;
use App\Support\MultiSupplier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fill EMPTY products.supplier_name (and import_source where that convention exists)
 * by matching our SKUs against each supplier's skus.txt and cached feed on this server.
 * Never overwrites an existing tag, never creates, publishes or reprices products.
 *
 *   php artisan suppliers:tag                 # dry run (default): CSV report only
 *   php artisan suppliers:tag --apply         # write tags + offer links, with backup
 *   php artisan suppliers:tag --rollback=storage/app/sale-backups/suppliertag-rollback-<stamp>.csv
 *
 * Reports (INTERNAL, private storage): storage/app/reports/suppliertag-<stamp>.csv + -summary.txt
 */
class SuppliersTag extends Command
{
    protected $signature = 'suppliers:tag
        {--apply : Write the tags (default is a dry run)}
        {--no-owner : For multi-supplier matches, never fill the tag (even when one supplier already syncs it via skus.txt)}
        {--include-feed-only : Also tag single feed-only matches for suppliers whose sync selects by supplier_name (Syntech/Esquire); this brings them into that sync}
        {--astrum-api : Also read the Astrum catalogue from the API (read-only)}
        {--rollback= : Undo an earlier --apply using its rollback CSV}
        {--stamp= : Fixed file stamp (tests)}';

    protected $description = 'Fill empty supplier tags from supplier SKU lists and cached feeds (dry run by default)';

    public function handle(SupplierSources $sources, SupplierTagger $tagger): int
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(0);
        if ($this->option('rollback')) {
            return $this->rollback((string) $this->option('rollback'));
        }
        if (! Schema::hasColumn('products', 'supplier_name')) {
            $this->error('products.supplier_name is missing; run migrations first.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        if ($apply && ! MultiSupplier::tableReady()) {
            $this->error('product_supplier_offers table missing; run migrations first.');

            return self::FAILURE;
        }
        $stamp = $this->option('stamp') ?: date('Ymd-His');

        $loaded = $sources->loadAll((bool) $this->option('astrum-api'));
        foreach ($loaded as $key => $src) {
            $this->line(sprintf('%-9s %s', $key, implode('; ', $src['notes'])));
        }

        $cols = ['id', 'sku', 'supplier_sku', 'supplier_name', 'import_source'];
        if (Schema::hasColumn('products', 'barcode')) {
            $cols[] = 'barcode';
        }
        $products = DB::table('products')->whereNull('deleted_at')->orderBy('id')->get($cols)
            ->map(function ($p) {
                $p->barcode = $p->barcode ?? null;

                return $p;
            });

        $plan = $tagger->plan($products, $loaded, $sources->configs(), [
            'owner_wins' => ! $this->option('no-owner'),
            'include_feed_only' => (bool) $this->option('include-feed-only'),
        ]);

        [$csv, $summary] = $this->writeReport($stamp, $plan, $loaded, $apply);
        $this->info(($apply ? '' : '[DRY RUN] ').'suppliers:tag '.json_encode($plan['stats']));
        $this->line('report: '.$csv);
        $this->line('summary: '.$summary);

        if (! $apply) {
            return self::SUCCESS;
        }

        return $this->write($stamp, $plan);
    }

    private function writeReport(string $stamp, array $plan, array $loaded, bool $apply): array
    {
        $dir = config('suppliers.tagging.report_dir');
        @mkdir($dir, 0775, true);
        $csv = "$dir/suppliertag-$stamp.csv";
        $fh = fopen($csv, 'wb');
        fputcsv($fh, ['product_id', 'sku', 'current_supplier_name', 'current_import_source', 'status', 'match_count', 'matches',
            'proposed_supplier_name', 'proposed_import_source', 'brings_into_sync', 'dup_candidate']);
        foreach ($plan['rows'] as $r) {
            fputcsv($fh, array_values($r));
        }
        fclose($fh);

        $lines = [($apply ? 'APPLY' : 'DRY RUN').' suppliers:tag '.date('c'), '', 'Sources:'];
        foreach ($loaded as $key => $src) {
            $lines[] = "  $key: ".implode('; ', $src['notes']);
        }
        $lines[] = '';
        $lines[] = 'Totals: '.json_encode($plan['stats']);
        $lines[] = '';
        $lines[] = 'Per supplier (matched = all products matched, skus_txt/feed = how, would_tag = blank tags it would fill, multi = also matched elsewhere):';
        foreach ($plan['per_supplier'] as $key => $c) {
            $lines[] = sprintf('  %-9s matched %5d  skus_txt %5d  feed %5d  would_tag %5d  multi %5d', $key, $c['matched'], $c['skus_txt'], $c['feed'], $c['would_tag'], $c['multi']);
        }
        $lines[] = '';
        $lines[] = 'Status counts in CSV:';
        foreach (array_count_values(array_column($plan['rows'], 'status')) as $st => $n) {
            $lines[] = "  $st: $n";
        }
        $summary = "$dir/suppliertag-$stamp-summary.txt";
        file_put_contents($summary, implode("\n", $lines)."\n");
        $this->line(implode("\n", array_slice($lines, count($loaded) + 3)));

        return [$csv, $summary];
    }

    private function write(string $stamp, array $plan): int
    {
        $dir = config('suppliers.tagging.backup_dir');
        @mkdir($dir, 0775, true);
        $backup = "$dir/suppliertag-before-$stamp.jsonl";
        $rollback = "$dir/suppliertag-rollback-$stamp.csv";
        $ids = array_keys($plan['tags']);
        $bf = fopen($backup, 'wb');
        $rf = fopen($rollback, 'wb');
        fputcsv($rf, ['product_id', 'sku', 'supplier_name_before', 'import_source_before', 'supplier_name_set', 'import_source_set']);
        $tagged = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table('products')->whereIn('id', $chunk)->get(['id', 'sku', 'supplier_name', 'import_source']) as $p) {
                $t = $plan['tags'][$p->id];
                if (trim((string) $p->supplier_name) !== '') {
                    continue; // tagged since the plan was built: never overwrite
                }
                fwrite($bf, json_encode(['id' => $p->id, 'sku' => $p->sku, 'supplier_name' => $p->supplier_name, 'import_source' => $p->import_source])."\n");
                $upd = ['supplier_name' => $t['supplier_name']];
                if ($t['import_source'] !== null && trim((string) $p->import_source) === '') {
                    $upd['import_source'] = $t['import_source'];
                }
                $n = DB::table('products')->where('id', $p->id)
                    ->where(fn ($w) => $w->whereNull('supplier_name')->orWhere('supplier_name', ''))
                    ->update($upd); // query builder: no model events / side effects
                if ($n) {
                    $tagged++;
                    fputcsv($rf, [$p->id, $p->sku, (string) $p->supplier_name, (string) $p->import_source, $upd['supplier_name'], $upd['import_source'] ?? '']);
                }
            }
        }
        fclose($bf);

        // Offer links: insert missing rows only; existing rows keep their cost/stock.
        $created = [];
        $now = now();
        $existing = [];
        foreach (DB::table('product_supplier_offers')->get(['product_id', 'supplier']) as $e) {
            $existing[$e->product_id.'|'.$e->supplier] = true;
        }
        foreach ($plan['offers'] as $o) {
            if (isset($existing[$o['product_id'].'|'.$o['supplier']])) {
                continue;
            }
            $existing[$o['product_id'].'|'.$o['supplier']] = true;
            $created[] = DB::table('product_supplier_offers')->insertGetId([
                'product_id' => $o['product_id'], 'supplier' => $o['supplier'], 'supplier_sku' => $o['supplier_sku'],
                'matched_by' => $o['matched_by'], 'cost_excl' => null, 'stock_qty' => null, 'feed_updated_at' => null,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        fclose($rf);
        file_put_contents("$dir/suppliertag-offers-$stamp.txt", implode("\n", $created)."\n");

        $this->info("Tagged $tagged products; created ".count($created).' offer links (cost/stock filled by suppliers:offers-refresh).');
        $this->line("backup: $backup");
        $this->line("rollback: $rollback");

        return self::SUCCESS;
    }

    private function rollback(string $file): int
    {
        $path = str_starts_with($file, '/') ? $file : base_path($file);
        if (! is_readable($path)) {
            $this->error('Rollback CSV not found.');

            return self::FAILURE;
        }
        $fh = fopen($path, 'rb');
        fgetcsv($fh);
        $n = 0;
        while (($r = fgetcsv($fh)) !== false) {
            [$id, , $nameBefore, $isBefore, $nameSet, $isSet] = array_pad($r, 6, '');
            $upd = ['supplier_name' => $nameBefore === '' ? null : $nameBefore];
            if ($isSet !== '') {
                $upd['import_source'] = $isBefore === '' ? null : $isBefore;
            }
            // Only undo values this job set (leave anything changed since then).
            $n += DB::table('products')->where('id', (int) $id)->where('supplier_name', $nameSet)->update($upd);
        }
        fclose($fh);
        $offers = preg_replace('/rollback-(.+)\.csv$/', 'offers-$1.txt', $path);
        $deleted = 0;
        if ($offers !== $path && is_readable($offers)) {
            $ids = array_filter(array_map('intval', file($offers, FILE_IGNORE_NEW_LINES)));
            foreach (array_chunk($ids, 500) as $chunk) {
                $deleted += DB::table('product_supplier_offers')->whereIn('id', $chunk)->delete();
            }
        }
        $this->info("Rolled back $n tags; removed $deleted offer links.");

        return self::SUCCESS;
    }
}
