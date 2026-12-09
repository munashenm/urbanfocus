# Supplier stock sync fix (9 Dec 2026)

Internal ops notes. Supplier names appear here and in the reports; none of it is customer-facing.
No price is ever lowered by anything in this change; manual / locked prices are never touched.

## New env flags (Munashe sets these in .env himself)

| Flag | Default | Recommended | Effect |
|---|---|---|---|
| `PINNACLE_SELECT_BY_TAG` | false | true, after one dry run | pinnacle:sync also covers products tagged Pinnacle (supplier_name, or import_source=pinnacle with no other tag), not only skus.txt. SKUs in the Syntech/Esquire/Astrum skus.txt are excluded. Stock only. |
| `SYNTECH_MISSING_OOS` | true | true | Syntech-tagged products missing from the feed go out of stock (still listed). `--keep-missing` disables it for one run. |
| `SYNTECH_MAX_MISSING_OOS_FRACTION` | 0.30 | 0.30 | If more than this share of in-stock tagged products is missing, missing-OOS is skipped for that run (logged). |
| `SYNTECH_MAX_FEED_AGE_HOURS` | 0 (report only) | 24, after checking `feed_age` in the log | Stop the run (nothing written) when the feed's own timestamp is older. |
| `ESQUIRE_MAX_FEED_AGE_HOURS` | 0 (report only) | 24, after checking `feed_age` in the log | Same for Esquire. |
| `CATALOG_OOS_ALWAYS_VISIBLE` | false | true | Every published out-of-stock product stays in search, shop, category and brand pages (in-stock first) with the ETA enquiry. |
| `STOCK_RECONCILE_MAX_OOS_FRACTION` | 0.30 | 0.30 | stock:reconcile --live aborts if more than this share of in-stock products would flip (when > 20 rows). |
| `STOCK_RECONCILE_MAX_OOS_ROWS` | 500 | 500 | Hard row cap for the same. |
| `SUPPLIER_SYNC_SCHEDULE` | false | false | Only set true if the cPanel sync crons are removed and a `schedule:run` cron exists (otherwise syncs run twice). |

After editing .env: `php artisan config:clear` (or wait for the next deploy).

## stock:reconcile (catalogue-wide)

Dry run by default. Local data only (cached feeds, pricelists, skus.txt, product_supplier_offers).

- Dry run: `php artisan stock:reconcile` -> `storage/app/reports/stock-reconcile-<stamp>.csv`, log `storage/logs/stock_reconcile.log`.
- Apply: `php artisan stock:reconcile --live` (add `--restock` to also put back in stock items a fresh supplier shows stock for; `--astrum-api` to use the live Astrum stock API).
  Writes `storage/app/sale-backups/stock-reconcile-before-<stamp>.jsonl` first.
- Rollback: `php artisan stock:reconcile --rollback=storage/app/sale-backups/stock-reconcile-before-<stamp>.jsonl` (dry), then add `--live`.
  Only rows still exactly as the tool left them are restored.

Rules: a product flips to out of stock only when every fresh source that lists it says 0. Anything
untraceable (no supplier data on the server, e.g. MiRO/Scoop/DCC, stale data, no stock figure) is
reported as `unverified` and never flipped, deleted or unpublished. Quote-only / availability-key items,
running Black Friday offers and multi-supplier-owned products are skipped.

## Running on the server (no SSH: one-off cron with a lock file)

```
# dry run once
cd ~/urbanfocus && [ ! -f storage/app/reconcile_dry.done ] && php artisan stock:reconcile && touch storage/app/reconcile_dry.done
```
Review the CSV, then the same pattern with `--live`, and remove the cron line afterwards.
Pinnacle: run `php artisan pinnacle:sync --dry-run` once with `PINNACLE_SELECT_BY_TAG=true` and check
`selected_by_tag`, and `storage/app/pinnacle/below_cost_report.csv` (review only, prices are not changed).

## Other changes

- Observer parity: supplier syncs (astrum, syntech, pinnacle, esquire, suppliers:resolve, reconcile) now set
  `last_in_stock_at`, and clear `oos_hidden_at` + re-publish when stock returns on a row that
  catalog:hide-stale-oos hid. Rows unpublished for any other reason stay unpublished.
