<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/**
 * Manual price lock.
 *
 * A product whose price was set deliberately (prices:apply, or the backfilled
 * floorfix1122 / compraise1122 / held8_1123 jobs) has products.price_locked_at set.
 * Automated writers (supplier syncs, repricers, catalogue importers) may still RAISE
 * such a price (e.g. a cost increase pushing the tier / no-loss floor up) but must
 * never write a price below the current one. Admin edits and prices:apply are not
 * restricted.
 */
final class ManualPriceLock
{
    private static ?bool $hasColumn = null;

    public static function column(): string
    {
        return 'price_locked_at';
    }

    public static function available(): bool
    {
        return self::$hasColumn ??= Schema::hasColumn('products', self::column());
    }

    /** Extra select columns for query-builder syncs (empty before the migration has run). */
    public static function selectColumns(): array
    {
        return self::available() ? [self::column()] : [];
    }

    public static function isLocked(object $product): bool
    {
        return ! empty($product->{self::column()} ?? null);
    }

    /**
     * Price an automated writer may set: the proposed price, except that a locked
     * product is never lowered below its current price.
     */
    public static function guard(object $product, float $proposed): float
    {
        $current = (float) ($product->price ?? 0);
        if ($current > 0 && $proposed < $current && self::isLocked($product)) {
            return $current;
        }

        return $proposed;
    }

    /** True when the guard blocked a decrease (for sync reports). */
    public static function blocks(object $product, float $proposed): bool
    {
        return self::guard($product, $proposed) !== $proposed;
    }

    /** Test helper: forget the cached schema check. */
    public static function flush(): void
    {
        self::$hasColumn = null;
    }
}
