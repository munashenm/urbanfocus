<?php

namespace App\Services;

use App\Models\Product;
use App\Support\CatalogStockGuard;
use App\Support\SafeCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * One-off data step (ops/quoteonly1203): switch the live, "In Stock" target-range
 * listings that no supplier backs to request-a-quote.
 *
 * - Prices are never written.
 * - Only SKUs in ops/quoteonly1203/quoteonly1203_skus.csv are considered, and any SKU
 *   that is no longer eligible when this runs (supplier-managed stock, supplier columns,
 *   a supplier cost or offer row, already out of stock, already flagged, inactive) is
 *   skipped and reported.
 * - A backup CSV of every changed row (prior in_stock, specifications, is_oos_listable,
 *   delivery_days) is written to storage/app/sale-backups before the update.
 * - rollback() restores those rows from a backup.
 *
 * Runs from migration 2026_12_03_000001_quote_only_no_supplier_catalogue, or by hand:
 *   php artisan catalog:quote-only [--live] [--rollback] [--backup=path]
 */
class QuoteOnlyBackfill
{
    public const SKU_CSV = 'ops/quoteonly1203/quoteonly1203_skus.csv';

    public const BACKUP_PREFIX = 'quoteonly1203_backup_';

    private const BACKUP_COLUMNS = [
        'id', 'sku', 'price', 'in_stock', 'stock_quantity', 'manage_stock',
        'is_oos_listable', 'delivery_days', 'specifications', 'backed_up_at',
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
                $skus[strtoupper($sku)] = $sku;
            }
        }
        fclose($fh);

        // Values are already strings; strval keeps them that way even if a
        // numeric-looking SKU had been used as an array key (PHP would cast
        // the key to int, which breaks MySQL whereIn('sku', ...) in strict mode).
        return array_map('strval', array_values($skus));
    }

    /**
     * @return array{rows: list<array<string, mixed>>, apply: int, skip: array<string, int>}
     */
    public function plan(?array $skus = null): array
    {
        $skus ??= $this->skus();
        $rows = [];
        $skip = [];
        $apply = 0;

        $found = [];
        foreach (array_chunk(array_map('strval', $skus), 200) as $chunk) {
            $upper = array_map(fn ($sku) => strtoupper((string) $sku), $chunk);
            foreach (Product::query()->whereIn(DB::raw('UPPER(TRIM(sku))'), $upper)->get() as $product) {
                $found[strtoupper(trim((string) $product->sku))][] = $product;
            }
        }

        foreach ($skus as $sku) {
            $matches = $found[strtoupper($sku)] ?? [];
            if ($matches === []) {
                $rows[] = ['sku' => $sku, 'action' => 'skip', 'reason' => 'not_found', 'product' => null];
                $skip['not_found'] = ($skip['not_found'] ?? 0) + 1;

                continue;
            }

            foreach ($matches as $product) {
                $reason = $this->skipReason($product);
                $rows[] = [
                    'sku' => $sku,
                    'action' => $reason === null ? 'apply' : 'skip',
                    'reason' => $reason ?? 'eligible',
                    'product' => $product,
                ];
                if ($reason === null) {
                    $apply++;
                } else {
                    $skip[$reason] = ($skip[$reason] ?? 0) + 1;
                }
            }
        }

        return ['rows' => $rows, 'apply' => $apply, 'skip' => $skip];
    }

    protected function skipReason(Product $product): ?string
    {
        $specs = is_array($product->specifications) ? $product->specifications : [];

        if (CatalogStockGuard::isMarked($specs)) {
            return 'already_quote_only';
        }
        if (trim((string) ($specs[CatalogStockGuard::AVAILABILITY_SPEC] ?? '')) !== '') {
            return 'has_availability_key';
        }
        if (! $product->is_active) {
            return 'not_published';
        }
        if (CatalogStockGuard::isSupplierBacked($product)) {
            return 'supplier_backed';
        }
        if (! $product->in_stock) {
            return 'already_not_in_stock';
        }

        return null;
    }

    /**
     * @param  list<string>|null  $skus  Override the committed SKU list (tests).
     * @return array{applied: int, skipped: array<string, int>, backup: ?string, skus: list<string>}
     */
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

        $backup = $this->writeBackup($todo, $backupDir);
        $result['backup'] = $backup;

        $hasListable = Schema::hasColumn('products', 'is_oos_listable');
        $now = now();

        foreach ($todo as $row) {
            /** @var Product $product */
            $product = $row['product'];
            $specs = CatalogStockGuard::quoteSpecs(is_array($product->specifications) ? $product->specifications : []);

            $update = [
                'in_stock' => false,
                'specifications' => json_encode($specs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => $now,
            ];
            if ($hasListable) {
                $update['is_oos_listable'] = true;
            }

            DB::table('products')->where('id', $product->id)->update($update);
            $result['applied']++;
        }

        $this->flushCaches();

        return $result;
    }

    /**
     * @return array{restored: int, skipped: int, backup: ?string}
     */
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

            $product = Product::query()->find((int) $row['id']);
            $current = $product && is_array($product->specifications) ? $product->specifications : [];
            // Only undo rows this step changed and nothing has changed since.
            if (! $product || ! CatalogStockGuard::isMarked($current)) {
                $out['skipped']++;

                continue;
            }

            if ($live) {
                $update = [
                    'in_stock' => (bool) $row['in_stock'],
                    'specifications' => $row['specifications'] === '' ? null : $row['specifications'],
                    'delivery_days' => $row['delivery_days'] === '' ? null : (int) $row['delivery_days'],
                    'updated_at' => now(),
                ];
                if ($hasListable && $row['is_oos_listable'] !== '' && $row['is_oos_listable'] !== null) {
                    $update['is_oos_listable'] = (bool) $row['is_oos_listable'];
                }
                DB::table('products')->where('id', $product->id)->update($update);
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
            /** @var Product $p */
            $p = $row['product'];
            $raw = DB::table('products')->where('id', $p->id)->first();
            fputcsv($fh, [
                $p->id,
                $p->sku,
                $p->price,
                $raw->in_stock ?? (int) $p->in_stock,
                $raw->stock_quantity ?? $p->stock_quantity,
                $raw->manage_stock ?? (int) $p->manage_stock,
                $hasListable ? ($raw->is_oos_listable ?? '') : '',
                $raw->delivery_days ?? '',
                $raw->specifications ?? '',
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
