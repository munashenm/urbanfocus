# held8_1123 — the 8 held-back items (one-off)

Approved by Munashe on 23 Nov 2026. Not part of compraise1122. This job uses its own folder, file names, lock, log and md5s.

| SKU | Change |
|---|---|
| 910202 | price R350 → R470 (no-loss floor). Product mapping unchanged. Confirm the correct supplier code with Pinnacle. |
| DS-K4H258S | price R460 → R470 |
| EAP215-BRIDGE-KIT | price R2,200 → R2,550, then out of stock (visible) until the supplier has stock |
| ARCHER MR402 | out of stock (visible, quote/ETA). Price unchanged at R1,200 |
| 02355NCG | out of stock (visible, quote/ETA). Price unchanged at R12,350 |
| UA-HUB-GATE | out of stock (visible, quote/ETA). Price unchanged at R6,190 |
| UF-WIFI6 | out of stock (visible, quote/ETA). Price unchanged at R2,330 |
| E1504TA-N82B0W | out of stock (visible, quote/ETA). Price unchanged at R8,400 |

## Steps (held8_1123_apply.sh)
1. md5 gate on `held8_1123_items.csv` and `held8_1123_job.php`.
2. Precheck. A row is skipped if:
   - the SKU is missing,
   - the live price differs from `expected_current_price`,
   - a sale is active, or
   - a price row isn't a raise.

   Skipped rows get no change at all, including the OOS step. A JSONL backup is written to `storage/app/sale-backups/held8_1123-before-<stamp>.jsonl` with price, sale, stock_quantity, in_stock, manage_stock, is_oos_listable and supplier_name. A rollback prices CSV is written beside it.
3. Dry run: `prices:apply --dry-run`, then a dry run of the sync hold and OOS step.
4. Live: `prices:apply` for the 3 price rows, then the sync hold and OOS step.
5. `optimize:clear`, then `merchant:feed-check --rebuild`, then an md5 recheck, then `git status`, then END in `~/held8_1123.log`.

## Out of stock without a sync flipping it back
How the supplier syncs pick products:
- **Pinnacle** (`pinnacle:sync`) is stock only. It takes products from `storage/app/pinnacle/skus.txt` and skips lines that start with `#`. While a product is listed and the feed shows qty > 0, every run sets `in_stock=1`. That would undo a manual OOS on 02355NCG and EAP215 (both have Pinnacle stock).
- **Astrum** takes products from `storage/app/astrum/skus.txt` and also skips `#` lines.
- **Syntech and Esquire** take products where `supplier_name` = Syntech/Esquire, or that appear in their `skus.txt`. A `#`-prefixed line matches no SKU, so commenting it out takes the product off that list.

The app has no per-product "stock hold" flag. The existing switch is the supplier `skus.txt` list, which import-new already treats as the sync membership list. So the job:
- holds every supplier sync lock (`storage/app/<supplier>/sync.lock`) while it works, so no sync runs halfway through the change;
- prefixes the SKU's line with `# held8_1123 ` in each supplier `skus.txt` that lists it, after saving `skus.txt.bak_held8_1123_<stamp>` beside the file;
- sets `stock_quantity=0`, `in_stock=0`, `manage_stock=1`, and sets `is_oos_listable` from `CatalogOosPolicy::isEligible` so the item stays visible with the quote CTA. The log prints `visible=NO` if an item fails the OOS listing policy.

Limits:
- The job prints a WARN if a product's `supplier_name` is Syntech or Esquire, because that sync would still select it. The job doesn't change `supplier_name`. If a WARN appears, that's a separate decision.
- Import-new commands leave existing products alone. They only add newly created SKUs to `skus.txt`, so the held lines won't be re-added.
- `hide-stale-oos` hides items that have been OOS for 90+ days. That covers these items if they stay unavailable.

To bring an item back into stock later, remove the `# held8_1123 ` prefix from its line, or restore the `.bak` file. The next sync will then set stock from the feed.

## Rollback
- Prices: `php artisan prices:apply storage/app/sale-backups/held8_1123-rollback-prices-<stamp>.csv`
- Stock fields: `php ops/held8_1123/held8_1123_job.php restore storage/app/sale-backups/held8_1123-before-<stamp>.jsonl`
- Sync lists: copy each `storage/app/<supplier>/skus.txt.bak_held8_1123_<stamp>` back over `skus.txt`. The log lists the files.
