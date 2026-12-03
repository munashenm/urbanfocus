# quoteonly1203: no-supplier target-range listings become request-a-quote

On 3 Dec 2026 the price trace found 70 live, "In Stock" target-range products (priced from
street prices, `stock_quantity = 0`, `manage_stock = 0`) that no supplier cost, feed match or
offer row backs. They were sellable with Add to Cart, so an order could be taken for stock nobody holds.

`quoteonly1203_skus.csv` (sku, name only; no costs) is the list. Migration
`2026_12_03_000001_quote_only_no_supplier_catalogue` and the artisan command
`catalog:quote-only` both run `App\Services\QuoteOnlyBackfill`.

## What it does to each SKU
- Skips it (and reports why) if it is no longer eligible: supplier-managed stock, a supplier
  column/cost, a `product_supplier_offers` row, already out of stock, already flagged, an existing
  availability key, inactive, or not found.
- Writes a backup first: `storage/app/sale-backups/quoteonly1203_backup_<timestamp>.csv`
  (id, sku, price, in_stock, stock_quantity, manage_stock, is_oos_listable, delivery_days,
  specifications, backed_up_at).
- Sets `in_stock = 0`, `is_oos_listable = 1`, and adds `Availability key = request_quote` plus
  `Quote reason = no_supplier_backing` to `specifications`. **Price, cost, stock quantity,
  images and copy are not touched.**
- Clears the feed caches.

The storefront then shows "REQUEST A QUOTE" with a Request a Quote button and no Add to Cart.
The quote-only listing stays out of the Google Merchant, PriceCheck and Facebook feeds and the
Bob Shop CSV/XML, and carries no price in structured data.

If a supplier sync later manages real stock on the product (`manage_stock = 1`,
`stock_quantity > 0`) the listing returns to normal by itself.

## Run / re-run
    php artisan catalog:quote-only            # dry run
    php artisan catalog:quote-only --live

## Roll back
    php artisan migrate:rollback --step=1     # while this is the newest migration; runs down(), restores from the newest backup
    # or, where there is no shell (cron):
    php artisan catalog:quote-only --rollback --live [--backup=/path/to/backup.csv]

Rollback restores `in_stock`, `specifications`, `delivery_days` and `is_oos_listable` only for
rows still flagged `no_supplier_backing`; it never writes a price.
