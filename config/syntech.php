<?php

// Syntech stock & price sync. The feed URL lives ONLY in .env (SYNTECH_FEED_URL).
return [
    'feed_url' => env('SYNTECH_FEED_URL'),
    'supplier_name' => env('SYNTECH_SUPPLIER_NAME', 'Syntech'),
    'vat' => 0.15,
    // v3 price floor
    'fee_percent' => 0.039,
    'fee_fixed' => 1.0,
    'min_profit' => 0.30,
    'cost_buffer' => 0.05,
    'free_shipping_threshold' => 1500,
    'shipping_excl' => 200,
    // Re-use a downloaded feed younger than this (minutes). Keeps us far below 5 downloads/hour.
    'feed_max_age_minutes' => (int) env('SYNTECH_FEED_MAX_AGE', 60),
    'http_timeout' => (int) env('SYNTECH_HTTP_TIMEOUT', 180),
    'chunk_size' => (int) env('SYNTECH_CHUNK', 100),
    'chunk_pause_ms' => (int) env('SYNTECH_CHUNK_PAUSE_MS', 500),
    // Price moves bigger than this (fraction) are logged and NOT applied unless --force-prices.
    'max_price_change' => (float) env('SYNTECH_MAX_PRICE_CHANGE', 0.40),
    // Tagged products missing from the feed -> out of stock (still listed, ETA enquiry). On by default.
    'missing_oos' => (bool) env('SYNTECH_MISSING_OOS', true),
    // Skip the missing-OOS step for a run when more than this share of in-stock tagged products is missing.
    'max_missing_oos_fraction' => (float) env('SYNTECH_MAX_MISSING_OOS_FRACTION', 0.30),
    // Stop (nothing written) when the feed's own timestamp is older than this. 0 = report the age only.
    'max_feed_age_hours' => (int) env('SYNTECH_MAX_FEED_AGE_HOURS', 0),
    // Optional extra SKU list (one per line), for products imported before supplier_name was set.
    'sku_file' => storage_path('app/syntech/skus.txt'),
    'storage_dir' => storage_path('app/syntech'),
    'import_dir' => storage_path('imports/syntech'),
];
