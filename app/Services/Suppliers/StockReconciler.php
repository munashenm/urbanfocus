<?php

namespace App\Services\Suppliers;

use App\Services\BlackFridaySpecialService;
use App\Support\MultiSupplier;
use App\Support\StockSyncParity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Catalogue-wide stock reconciler (stock:reconcile). Compares every published product's stock
 * with what the suppliers show right now, from LOCAL data only: each supplier's cached feed /
 * pricelist / skus.txt (SupplierSources) and product_supplier_offers rows. Never downloads a
 * feed, never prints a feed URL, never changes prices, never deletes or unpublishes anything.
 *
 * Per product the evidence from each supplier is one of:
 *   stock    a fresh source shows qty >= 1 (loose matches count: any hint of stock blocks a flip)
 *   zero     a fresh source lists it (exact code or skus.txt) with qty 0, or skus.txt lists it and
 *            the fresh feed no longer has it
 *   unknown  a source lists it but has no stock figure (e.g. Astrum catalogue without the stock
 *            API, or a pricelist without a qty column)
 *   stale    a source lists it but its data is older than suppliers.multi.fresh_hours
 * and the product's supplier tag counts as "unknown" when that supplier has no data on this
 * server (MiRO, Scoop, DCC, ...).
 *
 * Classification:
 *   backed       any "stock"                         -> stays in stock (restock candidate if OOS)
 *   no_stock     only "zero"                         -> in-stock product flips to out of stock
 *   unverified   anything else (no evidence, or zero mixed with unknown/stale) -> report only
 * Skipped (report only): quote-only / availability-key items, running Black Friday offers,
 * products owned by suppliers:resolve when the multi-supplier rule is on.
 */
class StockReconciler
{
    public const BACKUP_PREFIX = 'stock-reconcile-before-';

    public function __construct(private SupplierSources $sources, private SupplierTagger $tagger) {}

    /**
     * @param  array<string,array>|null  $loaded  SupplierSources::loadAll() result (tests pass their own)
     * @return array{stats: array<string,int|string>, rows: list<array<string,mixed>>, notes: array<string,list<string>>}
     */
    public function plan(?array $loaded = null, bool $astrumApi = false, ?int $now = null): array
    {
        $now ??= time();
        $loaded ??= $this->sources->loadAll($astrumApi);
        $configs = $this->sources->configs();
        $freshHours = (int) config('suppliers.multi.fresh_hours', 24);
        $fresh = [];
        $notes = [];
        foreach ($loaded as $key => $src) {
            $fresh[$key] = $src['updated_at'] !== null && ($now - (int) $src['updated_at']) <= $freshHours * 3600;
            $notes[$key] = array_merge($src['notes'] ?? [], [$fresh[$key] ? 'fresh' : 'not fresh / no data']);
        }

        $offers = [];
        if (MultiSupplier::tableReady()) {
            foreach (DB::table('product_supplier_offers')->get(['product_id', 'supplier', 'stock_qty', 'feed_updated_at']) as $o) {
                $offers[(int) $o->product_id][] = $o;
            }
        }
        $owned = MultiSupplier::ownedIds();
        $bf = app(BlackFridaySpecialService::class);

        $cols = ['id', 'sku', 'supplier_sku', 'barcode', 'supplier_name', 'import_source', 'in_stock', 'stock_quantity', 'manage_stock', 'specifications', 'is_active'];
        $cols = array_values(array_filter($cols, fn ($c) => Schema::hasColumn('products', $c)));

        $stats = ['products' => 0, 'in_stock' => 0, 'backed' => 0, 'no_stock' => 0, 'unverified' => 0, 'skipped' => 0,
            'to_oos' => 0, 'restock_candidates' => 0];
        $rows = [];

        $query = DB::table('products')->where('is_active', true);
        if (Schema::hasColumn('products', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }
        foreach ($query->orderBy('id')->cursor() as $raw) {
            $p = (object) array_intersect_key((array) $raw, array_flip($cols));
            $stats['products']++;
            $inStock = $this->inStock($p);
            if ($inStock) {
                $stats['in_stock']++;
            }

            $skip = $this->skipReason($p, $owned, $bf);
            $evidence = [];
            $maxQty = 0;
            foreach ($loaded as $key => $src) {
                $m = $this->tagger->matchOne($p, $src);
                if ($m === null) {
                    continue;
                }
                [$by, $code, $row] = $m;
                $exact = in_array($by, [SupplierTagger::STRONG, 'sku', 'supplier_sku'], true);
                if (! $fresh[$key]) {
                    $evidence[$key] = 'stale';
                } elseif ($row === null) {
                    // Listed in skus.txt but the fresh feed no longer carries it (same as the syncs' missing-OOS).
                    $evidence[$key] = ($by === SupplierTagger::STRONG && $src['rows']['exact'] !== []) ? 'zero' : 'unknown';
                } elseif (($row['stock'] ?? null) === null) {
                    $evidence[$key] = 'unknown';
                } elseif ((int) $row['stock'] > 0) {
                    $evidence[$key] = 'stock';
                    $maxQty = max($maxQty, (int) $row['stock']);
                } else {
                    $evidence[$key] = $exact ? 'zero' : 'unknown'; // a loose match never proves "no stock"
                }
            }
            foreach ($offers[(int) $p->id] ?? [] as $o) {
                $k = 'offer:'.$o->supplier;
                $ok = $o->feed_updated_at !== null && ($now - strtotime((string) $o->feed_updated_at)) <= $freshHours * 3600;
                if (! $ok) {
                    $evidence[$k] = 'stale';
                } elseif ($o->stock_qty === null) {
                    $evidence[$k] = 'unknown';
                } elseif ((int) $o->stock_qty > 0) {
                    $evidence[$k] = 'stock';
                    $maxQty = max($maxQty, (int) $o->stock_qty);
                } else {
                    $evidence[$k] = 'zero';
                }
            }
            // A supplier tag with no data on this server (MiRO, Scoop, DCC, unknown names) = unknown.
            $tagKey = $this->sources->keyForName($p->supplier_name ?? null);
            $tagName = trim((string) ($p->supplier_name ?? ''));
            if ($tagName !== '' && ($tagKey === null || (! isset($evidence[$tagKey]) && empty($loaded[$tagKey]['rows']['exact'])))) {
                $evidence['tag:'.($tagKey ?? strtolower($tagName))] = 'unknown';
            }

            $values = array_values($evidence);
            if (in_array('stock', $values, true)) {
                $class = 'backed';
            } elseif ($values !== [] && array_unique($values) === ['zero']) {
                $class = 'no_stock';
            } else {
                $class = 'unverified';
            }

            $action = 'none';
            if ($skip !== null) {
                $stats['skipped']++;
                $action = 'skip:'.$skip;
            } else {
                $stats[$class]++;
                if ($class === 'no_stock' && $inStock) {
                    $action = 'to_oos';
                    $stats['to_oos']++;
                } elseif ($class === 'backed' && ! $inStock) {
                    $action = 'restock_candidate';
                    $stats['restock_candidates']++;
                }
            }

            if ($action !== 'none' || ($inStock && $class === 'unverified')) {
                $rows[] = [
                    'id' => (int) $p->id,
                    'sku' => (string) $p->sku,
                    'supplier_name' => $tagName,
                    'in_stock' => $inStock,
                    'stock_quantity' => (int) ($p->stock_quantity ?? 0),
                    'manage_stock' => (bool) ($p->manage_stock ?? false),
                    'class' => $class,
                    'action' => $action,
                    'max_qty' => $maxQty,
                    'evidence' => $evidence,
                ];
            }
        }
        $stats['unverified_in_stock'] = count(array_filter($rows, fn ($r) => $r['class'] === 'unverified' && $r['in_stock'] && $r['action'] === 'none'));

        return ['stats' => $stats, 'rows' => $rows, 'notes' => $notes];
    }

    /**
     * Write the planned changes. Stock fields only (+ last_in_stock_at / oos_hidden_at bookkeeping).
     *
     * @return array{applied: int, restocked: int, backup: ?string, aborted: ?string}
     */
    public function apply(array $plan, bool $restock = false, ?string $backupDir = null, ?string $stamp = null, ?float $maxFraction = null, ?int $maxRows = null): array
    {
        $maxFraction ??= (float) config('suppliers.reconcile.max_oos_fraction', 0.30);
        $maxRows ??= (int) config('suppliers.reconcile.max_oos_rows', 500);
        $out = ['applied' => 0, 'restocked' => 0, 'backup' => null, 'aborted' => null];
        $toOos = array_values(array_filter($plan['rows'], fn ($r) => $r['action'] === 'to_oos'));
        $toIn = $restock ? array_values(array_filter($plan['rows'], fn ($r) => $r['action'] === 'restock_candidate' && $r['max_qty'] > 0)) : [];

        $inStock = max(1, (int) $plan['stats']['in_stock']);
        if (count($toOos) > $maxRows || (count($toOos) > 20 && count($toOos) / $inStock > $maxFraction)) {
            $out['aborted'] = sprintf('%d products would go out of stock (cap %d rows / %.0f%% of %d in stock); safety stop, nothing written.',
                count($toOos), $maxRows, 100 * $maxFraction, $inStock);

            return $out;
        }
        if ($toOos === [] && $toIn === []) {
            return $out;
        }

        $dir = $backupDir ?? (string) config('suppliers.multi.backup_dir', storage_path('app/sale-backups'));
        File::ensureDirectoryExists($dir);
        $path = $dir.'/'.self::BACKUP_PREFIX.($stamp ?? date('Ymd-His')).'.jsonl';
        $fh = fopen($path, 'wb');
        foreach (array_merge($toOos, $toIn) as $r) {
            $cur = DB::table('products')->where('id', $r['id'])->first();
            if (! $cur) {
                continue;
            }
            $goingOut = $r['action'] === 'to_oos';
            $upd = $goingOut
                ? ['in_stock' => false, 'stock_quantity' => 0]
                : ['in_stock' => true, 'stock_quantity' => (int) $r['max_qty'], 'manage_stock' => true];
            fwrite($fh, json_encode([
                'id' => (int) $cur->id, 'sku' => (string) $cur->sku, 'action' => $r['action'],
                'before' => ['in_stock' => (bool) $cur->in_stock, 'stock_quantity' => (int) $cur->stock_quantity, 'manage_stock' => (bool) $cur->manage_stock,
                    'is_active' => (bool) $cur->is_active, 'oos_hidden_at' => $cur->oos_hidden_at ?? null, 'last_in_stock_at' => $cur->last_in_stock_at ?? null],
                'after' => $upd,
            ])."\n");
            StockSyncParity::write((int) $cur->id, $upd, (bool) $r['in_stock']);
            $goingOut ? $out['applied']++ : $out['restocked']++;
        }
        fclose($fh);
        $out['backup'] = $path;

        return $out;
    }

    /**
     * Restore rows from a backup, only where the row is still exactly as this tool left it.
     *
     * @return array{restored: int, skipped: int}
     */
    public function rollback(string $path, bool $live): array
    {
        $out = ['restored' => 0, 'skipped' => 0];
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $j = json_decode($line, true);
            if (! is_array($j) || empty($j['id'])) {
                continue;
            }
            $cur = DB::table('products')->where('id', (int) $j['id'])->first();
            $after = $j['after'] ?? [];
            if (! $cur || (bool) $cur->in_stock !== (bool) ($after['in_stock'] ?? false) || (int) $cur->stock_quantity !== (int) ($after['stock_quantity'] ?? 0)) {
                $out['skipped']++;

                continue;
            }
            if ($live) {
                $b = $j['before'];
                $upd = ['in_stock' => (bool) $b['in_stock'], 'stock_quantity' => (int) $b['stock_quantity'], 'manage_stock' => (bool) $b['manage_stock'],
                    'is_active' => (bool) $b['is_active'], 'updated_at' => now()];
                foreach (['oos_hidden_at', 'last_in_stock_at'] as $c) {
                    if (Schema::hasColumn('products', $c)) {
                        $upd[$c] = $b[$c] ?? null;
                    }
                }
                DB::table('products')->where('id', (int) $j['id'])->update($upd);
            }
            $out['restored']++;
        }

        return $out;
    }

    /** Internal CSV (supplier names in the evidence column: CONFIDENTIAL, never customer-facing). */
    public function writeReport(array $plan, string $path): string
    {
        File::ensureDirectoryExists(dirname($path));
        $fh = fopen($path, 'wb');
        fputcsv($fh, ['product_id', 'sku', 'supplier_tag', 'in_stock_now', 'qty_now', 'class', 'action', 'best_supplier_qty', 'evidence']);
        foreach ($plan['rows'] as $r) {
            $ev = [];
            foreach ($r['evidence'] as $k => $v) {
                $ev[] = "$k=$v";
            }
            fputcsv($fh, [$r['id'], $r['sku'], $r['supplier_name'], (int) $r['in_stock'], $r['stock_quantity'], $r['class'], $r['action'], $r['max_qty'], implode('; ', $ev)]);
        }
        fclose($fh);

        return $path;
    }

    private function inStock(object $p): bool
    {
        if (! empty($p->manage_stock)) {
            return (int) ($p->stock_quantity ?? 0) > 0;
        }

        return (bool) ($p->in_stock ?? false);
    }

    private function skipReason(object $p, array $owned, BlackFridaySpecialService $bf): ?string
    {
        $specs = is_string($p->specifications ?? null) ? json_decode($p->specifications, true) : ($p->specifications ?? null);
        if (is_array($specs)) {
            $key = trim((string) ($specs['Availability key'] ?? ''));
            if ($key !== '' && array_key_exists($key, (array) config('specialist.availability', []))) {
                return 'availability_key';
            }
            if (! empty($specs['Quote only']) || ! empty($specs['quote_only'])) {
                return 'quote_only';
            }
        }
        if (isset($owned[(int) $p->id])) {
            return 'multi_supplier_resolve';
        }
        try {
            $model = new \App\Models\Product;
            $model->forceFill(['id' => $p->id, 'sku' => $p->sku, 'supplier_sku' => $p->supplier_sku ?? null]);
            if ($bf->isActiveOfferItem($model)) {
                return 'black_friday_active';
            }
        } catch (\Throwable) {
            // No Black Friday config: no running offer.
        }

        return null;
    }
}
