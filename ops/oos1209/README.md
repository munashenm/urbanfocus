# oos1209: stopgap, unbacked "In Stock" products to out of stock (9 Dec 2026)

Approved by Munashe 9 Dec 2026 10:37 (Europe/Warsaw).

## What it does
Marks the 50 SKUs in `oos1209_skus.csv` out of stock (`in_stock=0`, `stock_quantity=0`,
`is_oos_listable=1`). They stay published: the product page shows the out-of-stock label and the
**Request a quote / Ask for ETA** form (emails sales@urbanfocus.co.za). Price, cost, published state,
descriptions and images are not touched. Nothing is deleted or unpublished.

Each SKU was live "In Stock" on 9 Dec 10:28 while no supplier showed stock:
- Pinnacle feed 9 Dec 09:27 GMT: qty 0 or not listed (exact StockCode)
- Syntech 20 Nov, Esquire and Astrum 22 Nov snapshots: no stock
- MiRO live product pages (checked 9 Dec): no stock or no listing

Includes BTO203_PA14250 (Dell Pro 14 Premium; never in Pinnacle's feed; Pinnacle site "In Stock: No").

Skipped at run time (reported, not changed): SKU not found, inactive, already out of stock,
quote-only (availability key), or in a running Black Friday offer.

## Not changed (28 of the original 78), see `oos1209_dropped.csv`
- `TAPO-C110`: MiRO live page TP-TAPO-C110: structured data says InStock (visible badge: Sold Out; signals conflict, verify)
- `TL-MR3020`: MiRO live page TP-MR3020: structured data says InStock (visible badge: Sold Out; signals conflict, verify)
- `UE330`: MiRO live page TP-UE330: structured data says InStock
- `TAPO-L900-5`: MiRO live page TP-TAPO-L900-5: structured data says InStock (visible badge: Sold Out; signals conflict, verify)
- `TL-SG1218MPE`: MiRO live page TP-SG1218MPE: structured data says InStock (visible badge: Low stock levels)
- `ARCHER-T2U`: MiRO live page TP-ARCHERT2U: structured data says InStock (visible badge: Sold Out; signals conflict, verify)
- `ARCHER-T2UB-NANO`: MiRO live page TP-T2UB-NANO: structured data says InStock
- `LS1005G`: MiRO live page TP-LS1005G: structured data says InStock (visible badge: Sold Out; signals conflict, verify)
- `MS108G`: MiRO live page MRC-MS108G: structured data says InStock (visible badge: Sold Out; signals conflict, verify)
- `M7000`: MiRO live page TP-M7000: structured data says InStock
- `TL-SF1024D`: MiRO live page TP-SF1024D: structured data says InStock (visible badge: Low stock levels)
- `MR80X`: MiRO live page MRC-MR80X: structured data says InStock (visible badge: Low stock levels)
- `TL-SF1006P`: MiRO live page TP-SF1006P: structured data says InStock (visible badge: Low stock levels)
- `CPE510`: MiRO live page TP-CPE510: structured data says InStock (visible badge: Sold Out; signals conflict, verify)
- `SG3452XP`: MiRO live page TP-SG3452XP: structured data says InStock
- `VIGI-NVR1104H-4P`: MiRO live page TP-VIGI-NVR1104H-4P: structured data says InStock (visible badge: Low stock levels)
- `POE150S`: MiRO live page TP-POE150S: structured data says InStock (visible badge: Sold Out; signals conflict, verify)
- `AC10`: MiRO live page MRC-AC10: structured data says InStock (visible badge: Sold Out; signals conflict, verify)
- `MA14N`: MiRO live page MRC-MA14N: structured data says InStock
- `TAPO C560WS`: MiRO live page TP-TAPO-C560WS: structured data says InStock (visible badge: Sold Out; signals conflict, verify)
- `EAP215-BRIDGE KIT`: MiRO live page TP-EAP215-Bridge-KIT: structured data says InStock (visible badge: Sold Out; signals conflict, verify)
- `VIGI-NVR4032H`: MiRO live page TP-VIGI-NVR4032H: structured data says InStock (visible badge: Low stock levels)
- `DECO-M4-1-PACK`: MiRO live page shows TP-DECOM4-1P in stock
- `DECO-X10-2-PACK`: MiRO live page shows TP-DECOX10-2P in stock
- `AC12G`: MiRO live page shows MRC-AC12G in stock
- `ZEPER/1UBP/B`: Pinnacle feed 9 Dec shows qty 324 (exact code; earlier list collided with ZEPER/1U/BP/B)
- `140423`: older undated Syntech snapshot shows qty 40 (20 Nov shows 0) - verify
- `HSC308S16Z1-8G`: older undated Syntech snapshot shows qty 28 (20 Nov shows 0) - verify

## How it runs
Runs automatically on the next autodeploy (`php artisan migrate --force`) through migration
`2026_12_09_000001_oos_stopgap_unbacked_in_stock`. The migration writes the backup first:
`storage/app/sale-backups/oos1209_backup_<stamp>.csv` (id, sku, prior in_stock, stock_quantity,
manage_stock, is_oos_listable, updated_at). Result is logged to `storage/logs/laravel.log` (`oos1209 applied`).

By hand (one-off cron, no shell):
```
php artisan catalog:oos-stopgap-1209              # dry run
php artisan catalog:oos-stopgap-1209 --live       # apply (no-op for rows already done)
```

## Rollback
```
php artisan catalog:oos-stopgap-1209 --rollback          # dry run
php artisan catalog:oos-stopgap-1209 --rollback --live   # restore from newest backup
php artisan catalog:oos-stopgap-1209 --rollback --live --backup=storage/app/sale-backups/oos1209_backup_<stamp>.csv
```
or `php artisan migrate:rollback --step=1` (only if this is the latest migration). Rows a supplier
sync has since put back in stock are left alone. Then `php artisan optimize:clear` and
`php artisan merchant:feed-check --rebuild`.

Note: the daily `catalog:refresh-oos-listable --live` cron (if present) recomputes `is_oos_listable`
from the quality bar; the product pages stay reachable and show the ETA form either way.
