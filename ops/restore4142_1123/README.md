# restore4142_1123: restore approved prices if a sync lowered them (one-off, raise-only)

For each SKU in `restore4142_1123_targets.csv` (54 from floorfix1122 + 77 from compraise1122, with their approved targets), the precheck:
- passes the row only if the live price is now **below** the approved target and no sale is active;
- leaves alone anything at or above target (e.g. a cost rise pushed it higher) or on sale;
- writes a JSONL backup and a rollback CSV to `storage/app/sale-backups/`.

The script then runs a dry run, `prices:apply` live (which also sets the manual price lock once the `price_locked_at` migration has run), `optimize:clear`, `merchant:feed-check --rebuild`, and writes END to `~/restore4142_1123.log`.

When nothing was reverted, it logs "Nothing to restore" and changes nothing.

Rollback: `php artisan prices:apply storage/app/sale-backups/restore4142_1123-rollback-<stamp>.csv`
