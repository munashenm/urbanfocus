<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Supplier syncs write stock with query-builder updates (no model events, no image/SEO side
 * effects), so ProductObserver::applyOosListingState never runs for them. This applies the
 * same stock bookkeeping to a sync's update:
 *
 *  - last_in_stock_at = now whenever the product was or is in stock (so it records when it
 *    went out of stock, and catalog:hide-stale-oos measures from a real time);
 *  - when stock returns on a row that catalog:hide-stale-oos unpublished (oos_hidden_at set),
 *    clear oos_hidden_at and re-publish it (is_active = 1). Rows unpublished for any other
 *    reason (oos_hidden_at null) are never re-published.
 *
 * Price, cost and every other field are untouched.
 */
final class StockSyncParity
{
    private static array $cols = [];

    public static function flush(): void
    {
        self::$cols = [];
    }

    private static function has(string $col): bool
    {
        return self::$cols[$col] ??= Schema::hasColumn('products', $col);
    }

    /**
     * Add the bookkeeping fields to an update array (only when it changes stock).
     *
     * @param  array<string,mixed>  $upd  the sync's update (stock_quantity / in_stock / manage_stock ...)
     * @param  bool  $wasInStock  stock state before the update
     */
    public static function augment(array $upd, bool $wasInStock): array
    {
        if (! array_key_exists('in_stock', $upd) && ! array_key_exists('stock_quantity', $upd)) {
            return $upd;
        }
        $nowInStock = self::inStockAfter($upd);
        if (($wasInStock || $nowInStock) && self::has('last_in_stock_at')) {
            $upd['last_in_stock_at'] = now();
        }

        return $upd;
    }

    /** True when the update leaves the product in stock (in_stock flag, or a positive quantity). */
    public static function inStockAfter(array $upd): bool
    {
        if (array_key_exists('in_stock', $upd)) {
            return (bool) $upd['in_stock'];
        }

        return (int) ($upd['stock_quantity'] ?? 0) > 0;
    }

    /** Re-publish a row hidden by catalog:hide-stale-oos when stock has returned. Returns rows changed. */
    public static function republishIfRestocked(int $id, array $upd): int
    {
        if (! self::inStockAfter($upd) || ! self::has('oos_hidden_at')) {
            return 0;
        }

        return DB::table('products')->where('id', $id)->whereNotNull('oos_hidden_at')
            ->update(['oos_hidden_at' => null, 'is_active' => true]);
    }

    /** augment() + update + republishIfRestocked() in one call (what the syncs use). */
    public static function write(int $id, array $upd, bool $wasInStock): void
    {
        $upd = self::augment($upd, $wasInStock);
        DB::table('products')->where('id', $id)->update($upd + (array_key_exists('updated_at', $upd) ? [] : ['updated_at' => now()]));
        self::republishIfRestocked($id, $upd);
    }
}
