<?php

// MiRO stock import from a CSV dropped in storage/app/miro/. Never scrapes the website.
// Price is left alone unless the file has an ex-VAT cost column, and then only to
// raise a selling price that is under the no-loss floor.

return [
    'supplier_name' => env('MIRO_SUPPLIER_NAME', 'MiRO'),
    'storage_dir' => storage_path('app/miro'),
    'max_file_age_hours' => (int) env('MIRO_MAX_FILE_AGE_HOURS', 336),
    'max_oos_fraction' => (float) env('MIRO_MAX_OOS_FRACTION', 0.30),
    'max_price_change' => (float) env('MIRO_MAX_PRICE_CHANGE', 0.40),
    'min_rows' => (int) env('MIRO_MIN_ROWS', 1),
    'missing_oos' => (bool) env('MIRO_MISSING_OOS', true),
];
