<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stock guard for the curated catalogues (target-range, specialist, high-margin).
 *
 * Those catalogues are priced from street prices, not from a dealer cost. A listing
 * that no supplier feed, supplier cost or supplier link backs must never be sold as
 * "In Stock": it is shown as "Request a quote" (the existing specialist
 * 'request_quote' availability key), so the storefront has no Add to Cart and the
 * Google / Facebook / PriceCheck feeds leave it out (quote-only listings carry the
 * 'no_price' merchant issue). Prices are never touched by this class.
 *
 * Products flagged by this guard carry two hidden specification keys:
 *   'Availability key' = request_quote
 *   'Quote reason'     = no_supplier_backing
 * and are released automatically (see Product::availabilityKey) once a supplier sync
 * manages real stock on them (manage_stock = 1 and stock_quantity > 0).
 */
final class CatalogStockGuard
{
    public const QUOTE_KEY = 'request_quote';

    public const AVAILABILITY_SPEC = 'Availability key';

    public const REASON_SPEC = 'Quote reason';

    public const REASON_VALUE = 'no_supplier_backing';

    public const INTENDED_SPEC = 'Intended availability';

    private static ?bool $hasOffersTable = null;

    /** @param  array<string, mixed>|null  $specs */
    public static function isMarked(?array $specs): bool
    {
        return ($specs[self::REASON_SPEC] ?? '') === self::REASON_VALUE;
    }

    /**
     * True when a supplier is tied to the product: a supplier-managed stock count,
     * supplier columns written by an importer, a supplier cost, or a supplier offer row.
     * The catalogue's own implied cost_price does not count.
     */
    public static function isSupplierBacked(object $product): bool
    {
        if (! empty($product->manage_stock ?? null)) {
            return true;
        }

        foreach (['supplier_name', 'supplier_sku', 'supplier_id'] as $column) {
            $value = $product->{$column} ?? null;
            if ($value !== null && trim((string) $value) !== '') {
                return true;
            }
        }

        if ((float) ($product->supplier_cost_price ?? 0) > 0) {
            return true;
        }

        return self::hasSupplierOffer($product);
    }

    public static function hasSupplierOffer(object $product): bool
    {
        $id = (int) ($product->id ?? 0);
        if ($id <= 0) {
            return false;
        }

        self::$hasOffersTable ??= Schema::hasTable('product_supplier_offers');
        if (! self::$hasOffersTable) {
            return false;
        }

        return DB::table('product_supplier_offers')->where('product_id', $id)->exists();
    }

    /** True while a supplier sync manages a positive stock count on the product. */
    public static function hasLiveSupplierStock(object $product): bool
    {
        return ! empty($product->manage_stock ?? null) && (int) ($product->stock_quantity ?? 0) > 0;
    }

    /**
     * Specifications for a product created from a catalogue: request-a-quote, with the
     * catalogue's own availability label kept as a hidden note.
     *
     * @param  array<string, mixed>  $specs
     * @return array<string, mixed>
     */
    public static function quoteSpecs(array $specs): array
    {
        $intended = trim((string) ($specs[self::AVAILABILITY_SPEC] ?? ''));
        if ($intended !== '' && $intended !== self::QUOTE_KEY) {
            // Licences and similar are quote-only by nature: keep their own wording.
            if (config("specialist.availability.{$intended}.quote")) {
                $specs[self::REASON_SPEC] = self::REASON_VALUE;

                return $specs;
            }

            $specs[self::INTENDED_SPEC] = $intended;
        }

        $specs[self::AVAILABILITY_SPEC] = self::QUOTE_KEY;
        $specs[self::REASON_SPEC] = self::REASON_VALUE;

        return $specs;
    }

    /**
     * Stock fields for a product created from a catalogue. A brand-new catalogue row has
     * no supplier behind it, so it is never in stock.
     *
     * @param  array<string, mixed>  $specs
     * @return array<string, mixed>
     */
    public static function newListingState(array $specs): array
    {
        $state = [
            'in_stock' => false,
            'stock_quantity' => 0,
            'manage_stock' => false,
            'specifications' => self::quoteSpecs($specs),
        ];

        // Sync creates use Product::withoutEvents, so the observer never sets this flag;
        // without it a not-in-stock listing would be hidden from the shop.
        if (Schema::hasColumn('products', 'is_oos_listable')) {
            $state['is_oos_listable'] = true;
        }

        return $state;
    }

    /**
     * Specifications to write when a catalogue sync refreshes an existing listing: the
     * availability keys already on the product win, so a refresh never undoes the guard
     * and never stamps a catalogue lead-time label onto a supplier-backed product.
     *
     * @param  array<string, mixed>  $fresh
     * @return array<string, mixed>
     */
    public static function specsForUpdate(object $product, array $fresh): array
    {
        $existing = is_array($product->specifications ?? null) ? $product->specifications : [];

        if (self::isMarked($existing)) {
            foreach ([self::AVAILABILITY_SPEC, self::REASON_SPEC, self::INTENDED_SPEC] as $key) {
                if (array_key_exists($key, $existing)) {
                    $fresh[$key] = $existing[$key];
                }
            }

            return $fresh;
        }

        if (self::isSupplierBacked($product)) {
            if (array_key_exists(self::AVAILABILITY_SPEC, $existing)) {
                $fresh[self::AVAILABILITY_SPEC] = $existing[self::AVAILABILITY_SPEC];
            } else {
                unset($fresh[self::AVAILABILITY_SPEC]);
            }
        }

        return $fresh;
    }

    /** A catalogue refresh may only write a price on a listing no supplier backs. */
    public static function mayCatalogueSetPrice(object $product): bool
    {
        return ! self::isSupplierBacked($product);
    }

    /** Test helper: forget the cached schema check. */
    public static function flush(): void
    {
        self::$hasOffersTable = null;
    }
}
