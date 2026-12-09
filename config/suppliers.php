<?php

/*
| Multi-supplier tagging and offers. INTERNAL ONLY: supplier names, costs and
| stock per supplier must never appear in customer-facing output (views, feeds,
| schema, public APIs).
|
| Keys are canonical supplier keys. 'name' is the products.supplier_name value
| used for that supplier (matches the existing tags in the database).
*/

$syntechQty = ['cptstock', 'jhbstock', 'dbnstock'];

return [
    'sources' => [
        'syntech' => [
            'name' => env('SYNTECH_SUPPLIER_NAME', 'Syntech'),
            'sku_file' => storage_path('app/syntech/skus.txt'),
            // Cached feed downloaded by syntech:sync (local file only, never downloaded here).
            'feed' => ['path' => storage_path('app/syntech/feed.xml'), 'item' => 'product', 'min_depth' => 2,
                'code' => 'sku', 'ean' => 'ean', 'qty' => $syntechQty, 'cost' => 'price', 'updated' => null],
            // syntech:sync selects products by supplier_name OR skus.txt, so tagging a product
            // that is only matched via the feed brings it into that sync (prices included).
            'sync_selects_by_tag' => true,
            'reprices' => true,
            'import_source' => null,
        ],
        'esquire' => [
            'name' => env('ESQUIRE_SUPPLIER_NAME', 'Esquire'),
            'sku_file' => storage_path('app/esquire/skus.txt'),
            'feed' => ['path' => storage_path('app/esquire/feed.xml'), 'item' => 'Product', 'min_depth' => 0,
                'code' => 'ProductCode', 'ean' => null, 'qty' => ['AvailableQty'], 'cost' => 'Price', 'updated' => null],
            'sync_selects_by_tag' => true,
            // Esquire's <Price> basis is unconfirmed: it is only treated as an ex-VAT cost (and
            // used for pricing) when ESQUIRE_PRICE_BASIS=cost_excl, same as esquire:sync.
            'reprices' => env('ESQUIRE_PRICE_BASIS', 'stock_only') === 'cost_excl',
            'import_source' => null,
        ],
        'pinnacle' => [
            'name' => env('PINNACLE_SUPPLIER_NAME', 'Pinnacle'),
            'sku_file' => storage_path('app/pinnacle/skus.txt'),
            // item null = any element with a <code> child (Pinnacle's node name varies).
            'feed' => ['path' => storage_path('app/pinnacle/feed.xml'), 'item' => null, 'min_depth' => 0,
                'code' => 'StockCode', 'ean' => 'BarcodeEAN', 'qty' => ['ProdQty'], 'cost' => 'ProdPriceExclVAT', 'updated' => 'LastUpdated'],
            'sync_selects_by_tag' => false, // pinnacle:sync uses skus.txt only
            'reprices' => false,            // Pinnacle is stock-only by agreement
            'import_source' => 'pinnacle',
        ],
        'astrum' => [
            'name' => 'Astrum',
            'sku_file' => storage_path('app/astrum/skus.txt'),
            'feed' => null, // live API only (--astrum-api); never cached to disk
            'api' => 'astrum',
            'sync_selects_by_tag' => false, // astrum:sync uses skus.txt only
            'reprices' => true,
            'import_source' => 'astrum',
        ],
        'miro' => [
            'name' => 'MiRO',
            'sku_file' => storage_path('app/miro/skus.txt'),
            // Optional CSV price list: header with sku/code, cost_excl/cost, stock/qty columns.
            'pricelist' => storage_path('app/miro/pricelist.csv'),
            'feed' => null,
            'sync_selects_by_tag' => false,
            'reprices' => false, // no automated MiRO sync exists
            'import_source' => null,
        ],
        'scoop' => [
            'name' => 'Scoop',
            'sku_file' => storage_path('app/scoop/skus.txt'),
            'pricelist' => storage_path('app/scoop/pricelist.csv'),
            'feed' => null,
            'sync_selects_by_tag' => false,
            'reprices' => false,
            'import_source' => 'scoop',
        ],
    ],

    'tagging' => [
        'report_dir' => storage_path('app/reports'),
        'backup_dir' => storage_path('app/sale-backups'),
    ],

    // stock:reconcile safety caps (the command is a dry run unless --live).
    'reconcile' => [
        'max_oos_fraction' => (float) env('STOCK_RECONCILE_MAX_OOS_FRACTION', 0.30),
        'max_oos_rows' => (int) env('STOCK_RECONCILE_MAX_OOS_ROWS', 500),
    ],

    // Optional: run the supplier syncs from Laravel's scheduler (needs the cPanel
    // `artisan schedule:run` cron). OFF by default so nothing runs twice alongside the
    // existing per-sync cPanel crons. Remove those crons before switching this on.
    'schedule' => [
        'enabled' => (bool) env('SUPPLIER_SYNC_SCHEDULE', false),
    ],

    'multi' => [
        // Master switch. When false nothing changes on the site: syncs behave exactly as
        // before and suppliers:resolve only writes a dry-run report.
        'enabled' => (bool) env('MULTI_SUPPLIER_ENABLED', false),
        // An offer counts only when its feed was updated within this many hours.
        'fresh_hours' => (int) env('MULTI_SUPPLIER_FRESH_HOURS', 24),
        'min_stock' => 1,
        // Tie-break when two fresh in-stock offers have the same cost: earlier = preferred
        // (better delivery / warranty). PROVISIONAL ORDER: confirm with Munashe.
        'preference' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'MULTI_SUPPLIER_PREFERENCE', 'syntech,esquire,astrum,pinnacle,miro,scoop'
        ))))),
        'report_dir' => storage_path('app/reports'),
        'backup_dir' => storage_path('app/sale-backups'),
        // Decision 4 (29 Nov 2026): the rule only ever RAISES a current price, never lowers it,
        // so switching MULTI_SUPPLIER_ENABLED on can never cut a price (incl. below what the
        // Syntech sync's v3 pricing gives). Only change after Munashe approves lowering.
        'raise_only' => (bool) env('MULTI_SUPPLIER_RAISE_ONLY', true),
        // Safety: refuse to apply a price move bigger than this fraction in one run.
        'max_price_change' => (float) env('MULTI_SUPPLIER_MAX_PRICE_CHANGE', 0.40),
    ],
];
