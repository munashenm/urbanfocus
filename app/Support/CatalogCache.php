<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Drop catalogue and merchant-feed caches after a stock or price sync.
 * Does not ping search engines.
 */
class CatalogCache
{
    public static function forgetAfterSync(): void
    {
        foreach ([
            'feeds.google-merchant.xml',
            'feeds.bobshop.xml',
            'feeds.bobshop.bulkload.csv',
            'feeds.pricecheck.csv',
            'feeds.pricecheck.xml',
            'feeds.facebook-catalog.xml',
            'home.product_rows_v1',
            'home.product_rows_v2',
            'home.brands',
            'home.brands_v3',
            'sitemap.xml',
            'sitemap.main.v4',
            'sitemap.main.v5',
            'sitemap.main.v6',
            'sitemap.products.v1',
            'sitemap.images.v3',
        ] as $key) {
            Cache::forget($key);
        }

        foreach (glob(storage_path('app/feeds/*')) ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}
