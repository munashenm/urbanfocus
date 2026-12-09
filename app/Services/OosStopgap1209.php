<?php

namespace App\Services;

use App\Models\Product;
use App\Support\SafeCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * One-off data step (ops/oos1209): products that show "In Stock" on the site while no
 * supplier shows stock are switched to out of stock.
 *
 * - Only in_stock / stock_quantity (and is_oos_listable, so the item stays visible in the
 *   shop) are written. Price, cost, is_active, published state and everything else are
 *   never touched. Nothing is deleted or unpublished: the product page shows the
 *   "out of stock" label and the Request a quote / Ask for ETA form.
 * - Only SKUs in ops/oos1209/oos1209_skus.csv are considered. A SKU is skipped and
 *   reported when it is not found, inactive, already out of stock, quote-only
 *   (availability key) or in a running Black Friday offer.
 * - A backup CSV of every changed row is written to storage/app/sale-backups first.
 * - rollback() restores rows from that backup, but only rows still in the state this
 *   step left them in (so a later supplier restock is never undone).
 *
 * Runs from migration 2026_12_09_000001_oos_stopgap_unbacked_in_stock, or by hand:
 *   php artisan catalog:oos-stopgap-1209 [--live] [--rollback] [--backup=path]
 */
class OosStopgap1209
{
    public const SKU_CSV = 'ops/oos1209/oos1209_skus.csv';

    public const BACKUP_PREFIX = 'oos1209_backup_';

    private const BACKUP_COLUMNS = [
        'id', 'sku', 'in_stock', 'stock_quantity', 'manage_stock', 'is_oos_listable', 'updated_at', 'backed_up_at',
    ];

    /** @return list<string> */
    public function skus(?string $csvPath = null): array
    {
        $path = $csvPath ?? base_path(self::SKU_CSV);
        if (! is_readable($path)) {
            return [];
        }
        $fh = fopen($path, 'rb');
        $header = array_map(
            fn ($c) => strtolower(trim((string) $c, " \t\n\r\0\x0B\xEF\xBB\xBF")),
            fgetcsv($fh) ?: []
        );
        $col = array_search('sku', $header, true);
        $skus = [];
        while ($col !== false && ($row = fgetcsv($fh)) !== false) {
            $sku = trim((string) ($row[$col] ?? ''));
            if ($sku !== '') {
                $skus['k'.strtoupper($sku)] = $sku; // prefixed key: numeric SKUs never become int keys
            }
        }
        fclose($fh);

        return array_map('strval', array_values($skus));
    }

    /** @return array{rows: list<array<string, mixed>>, apply: int, skip: array<string, int>} */
    public function plan(?array $skus = null): array
    {
        $skus ??= $this->skus();
        $rows = [];
        $skip = [];
        $apply = 0;

        $found = [];
        foreach (array_chunk(array_map('strval', $skus), 200) as $chunk) {
            $upper = array_map(fn ($sku) => (string) strtoupper(trim((string) $sku)), $chunk);
            foreach (Product::query()->whereIn(DB::raw('UPPER(TRIM(sku))'), $upper)->get() as $product) {
                $found['k'.strtoupper(trim((string) $product->sku))][] = $product;
            }
        }

        $bf = app(BlackFridaySpecialService::class);
        foreach ($skus as $sku) {
            $matches = $found['k'.strtoupper(trim($sku))] ?? [];
            if ($matches === []) {
                $rows[] = ['sku' => $sku, 'action' => 'skip', 'reason' => 'not_found', 'product' => null];
                $skip['not_found'] = ($skip['not_found'] ?? 0) + 1;

                continue;
            }
            foreach ($matches as $product) {
                $reason = $this->skipReason($product, $bf);
                $rows[] = ['sku' => $sku, 'action' => $reason === null ? 'apply' : 'skip', 'reason' => $reason ?? 'eligible', 'product' => $product];
                if ($reason === null) {
                    $apply++;
                } else {
                    $skip[$reason] = ($skip[$reason] ?? 0) + 1;
                }
            }
        }

        return ['rows' => $rows, 'apply' => $apply, 'skip' => $skip];
    }

    protected function skipReason(Product $product, BlackFridaySpecialService $bf): ?string
    {
        if (! $product->is_active) {
            return 'not_published';
        }
        if ($product->availabilityKey() !== null) {
            return 'has_availability_key';
        }
        if (! $product->isAvailable()) {
            return 'already_out_of_stock';
        }
        try {
            if ($bf->isActiveOfferItem($product)) {
                return 'black_friday_active';
            }
        } catch (\Throwable) {
            // Missing Black Friday config: treat as no running offer.
        }

        return null;
    }

    /** @return array{applied: int, skipped: array<string, int>, backup: ?string, skus: list<string>} */
    public function apply(bool $live, ?string $backupDir = null, ?array $skus = null): array
    {
        $plan = $this->plan($skus);
        $todo = array_values(array_filter($plan['rows'], fn ($r) => $r['action'] === 'apply'));
        $result = [
            'applied' => 0,
            'skipped' => $plan['skip'],
            'backup' => null,
            'skus' => array_map(fn ($r) => (string) $r['sku'], $todo),
        ];
        if (! $live || $todo === []) {
            $result['applied'] = $live ? 0 : count($todo);

            return $result;
        }

        $result['backup'] = $this->writeBackup($todo, $backupDir);
        $hasListable = Schema::hasColumn('products', 'is_oos_listable');
        $now = now();
        foreach ($todo as $row) {
            $update = ['in_stock' => false, 'stock_quantity' => 0, 'updated_at' => $now];
            if ($hasListable) {
                $update['is_oos_listable'] = true; // keep it findable as "out of stock"
            }
            DB::table('products')->where('id', $row['product']->id)->update($update);
            $result['applied']++;
        }
        $this->flushCaches();

        return $result;
    }

    /** @return array{restored: int, skipped: int, backup: ?string} */
    public function rollback(bool $live, ?string $backupPath = null): array
    {
        $backupPath ??= $this->latestBackup();
        $out = ['restored' => 0, 'skipped' => 0, 'backup' => $backupPath];
        if ($backupPath === null || ! is_readable($backupPath)) {
            return $out;
        }
        $fh = fopen($backupPath, 'rb');
        $header = fgetcsv($fh) ?: [];
        $hasListable = Schema::hasColumn('products', 'is_oos_listable');
        while (($line = fgetcsv($fh)) !== false) {
            $row = array_combine($header, array_pad($line, count($header), null));
            if (! is_array($row) || empty($row['id'])) {
                continue;
            }
            $current = DB::table('products')->where('id', (int) $row['id'])->first();
            // Only undo rows still exactly as this step left them.
            if (! $current || (bool) $current->in_stock || (int) $current->stock_quantity !== 0) {
                $out['skipped']++;

                continue;
            }
            if ($live) {
                $update = [
                    'in_stock' => (bool) $row['in_stock'],
                    'stock_quantity' => (int) $row['stock_quantity'],
                    'updated_at' => now(),
                ];
                if ($hasListable && $row['is_oos_listable'] !== '' && $row['is_oos_listable'] !== null) {
                    $update['is_oos_listable'] = (bool) $row['is_oos_listable'];
                }
                DB::table('products')->where('id', (int) $row['id'])->update($update);
            }
            $out['restored']++;
        }
        fclose($fh);
        if ($live && $out['restored'] > 0) {
            $this->flushCaches();
        }

        return $out;
    }

    public function backupDir(): string
    {
        return storage_path('app/sale-backups');
    }

    public function latestBackup(?string $dir = null): ?string
    {
        $files = glob(($dir ?? $this->backupDir()).'/'.self::BACKUP_PREFIX.'*.csv') ?: [];
        sort($files);

        return $files === [] ? null : end($files);
    }

    /** @param  list<array<string, mixed>>  $todo */
    protected function writeBackup(array $todo, ?string $dir = null): string
    {
        $dir ??= $this->backupDir();
        File::ensureDirectoryExists($dir);
        $path = $dir.'/'.self::BACKUP_PREFIX.now()->format('Ymd_His').'.csv';
        $hasListable = Schema::hasColumn('products', 'is_oos_listable');
        $fh = fopen($path, 'wb');
        fputcsv($fh, self::BACKUP_COLUMNS);
        foreach ($todo as $row) {
            $raw = DB::table('products')->where('id', $row['product']->id)->first();
            fputcsv($fh, [
                $raw->id,
                $raw->sku,
                (int) (bool) $raw->in_stock,
                (int) $raw->stock_quantity,
                (int) (bool) $raw->manage_stock,
                $hasListable ? (($raw->is_oos_listable ?? null) === null ? '' : (int) (bool) $raw->is_oos_listable) : '',
                $raw->updated_at ?? '',
                now()->toDateTimeString(),
            ]);
        }
        fclose($fh);

        return $path;
    }

    protected function flushCaches(): void
    {
        try {
            foreach (glob(storage_path('app/feeds/*.xml')) ?: [] as $file) {
                @unlink($file);
            }
            foreach ([
                'feeds.pricecheck.csv', 'feeds.bobshop.xml', 'feeds.bobshop.bulkload.csv',
                'feeds.facebook-catalog.xml', 'feeds.google-merchant.xml', 'feeds.pricecheck.xml',
            ] as $key) {
                SafeCache::forget($key);
            }
        } catch (\Throwable) {
            // Feed caches also expire on their own TTL; the deploy hook clears the rest.
        }
    }
}
