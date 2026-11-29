<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature flag + ownership for the multi-supplier rule. When MULTI_SUPPLIER_ENABLED is
 * false (default) everything here is inert: owned() is empty, so every supplier sync
 * behaves exactly as before.
 *
 * When enabled, a product with offers from two or more suppliers is "owned" by
 * suppliers:resolve. The per-supplier syncs then skip it (no stock or price writes),
 * so they cannot fight over its stock (e.g. Esquire's missing-from-feed = OOS) or price.
 */
final class MultiSupplier
{
    public static function enabled(): bool
    {
        return (bool) config('suppliers.multi.enabled', false);
    }

    public static function tableReady(): bool
    {
        return Schema::hasTable('product_supplier_offers');
    }

    /** @return array<int,true> product ids with offers from 2+ suppliers (empty when disabled). */
    public static function ownedIds(): array
    {
        if (! self::enabled() || ! self::tableReady()) {
            return [];
        }

        return array_fill_keys(
            DB::table('product_supplier_offers')->select('product_id')->groupBy('product_id')
                ->havingRaw('COUNT(DISTINCT supplier) >= 2')->pluck('product_id')->map(fn ($v) => (int) $v)->all(),
            true
        );
    }

    /** @return array<string,true> upper-cased SKUs of owned products (empty when disabled). */
    public static function ownedSkus(): array
    {
        $ids = array_keys(self::ownedIds());
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table('products')->whereIn('id', $chunk)->pluck('sku') as $sku) {
                $out[strtoupper(trim((string) $sku))] = true;
            }
        }

        return $out;
    }

    /** Drop owned products from a sync's sku => id map. */
    public static function withoutOwned(array $skuToId): array
    {
        $owned = self::ownedIds();

        return $owned === [] ? $skuToId : array_filter($skuToId, fn ($id) => ! isset($owned[(int) $id]));
    }

    /** Drop owned products from a sync's skus.txt map (our SKU => supplier code). */
    public static function withoutOwnedSkus(array $listed): array
    {
        $owned = self::ownedSkus();

        return $owned === [] ? $listed
            : array_filter($listed, fn ($sku) => ! isset($owned[strtoupper(trim((string) $sku))]), ARRAY_FILTER_USE_KEY);
    }
}
