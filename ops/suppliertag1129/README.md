# suppliertag1129: supplier tagging DRY RUN (one-off, read-only)

Runs `php artisan suppliers:tag --astrum-api` **without `--apply`**. It matches every product's SKU / supplier_sku / barcode against each supplier's `storage/app/<supplier>/skus.txt`, the cached `feed.xml` the syncs already downloaded (Syntech, Esquire, Pinnacle), optional `pricelist.csv` (MiRO, Scoop) and the Astrum catalogue (read-only API call). **No database writes.** No feed is downloaded and no URL or key is printed.

Output (private storage, internal only):
- `storage/app/reports/suppliertag-<stamp>.csv`: one row per product needing a decision (status, matches, proposed tag, duplicate flags)
- `storage/app/reports/suppliertag-<stamp>-summary.txt`: totals and per-supplier counts (also printed to the log)

Statuses: `tag_single`, `tag_sync_owner` (several suppliers match but exactly one already syncs it via skus.txt), `multi_untagged`, `multi_synced_by_several`, `feed_only_needs_flag` (Syntech/Esquire feed-only match; tagging would pull it into that sync's price updates), `unmatched`, `tag_mismatch` (existing tag disagrees; never overwritten), `tagged_multi`.

## Run (after the PR is merged and autodeploy has pulled it)

One-off every-minute cron (leave the 11 regular crons in place):

```
* * * * * [ -e ~/suppliertag1129.lock ] || (touch ~/suppliertag1129.lock; md5sum /home/urbanzdc/urbanfocus/ops/suppliertag1129/suppliertag1129_apply.sh | grep -q '^a7745b2c0d2ab251d5981dc3a34edbe1 ' && bash /home/urbanzdc/urbanfocus/ops/suppliertag1129/suppliertag1129_apply.sh > ~/suppliertag1129.log 2>&1)
```

Wait for `END` in `~/suppliertag1129.log`, then delete the cron. If the log is empty after a minute, the md5 did not match (deploy not pulled yet): delete `~/suppliertag1129.lock` after the deploy and it runs on the next tick.

## Applying (separate approval)

Only after Munashe reviews the report: `php artisan suppliers:tag --apply --astrum-api` (fills blank tags only, writes `storage/app/sale-backups/suppliertag-before-<stamp>.jsonl` and `suppliertag-rollback-<stamp>.csv`). Rollback: `php artisan suppliers:tag --rollback=storage/app/sale-backups/suppliertag-rollback-<stamp>.csv`. That needs its own ops job.
