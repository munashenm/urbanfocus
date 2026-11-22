# Competitor-based price raise, 23 Nov 2026 (one-off)

This job raises the regular price (`products.price`) of 77 in-stock products that are priced below every verified in-stock competitor. Each new price sits just under the cheapest competitor: competitor price minus R1, rounded down to R10.

Competitor listings were rechecked live on 22–23 Nov 2026. A listing counts only if all of these hold:
- an exact SKU match (Shopify variant SKU) or the SKU appears in the Takealot title;
- it is in stock now;
- it is not a bundle, refurb or variant;
- the competitor is FirstShop or Takealot, or at least two stores agree.

The job never lowers a price. Where a cost is known, the new price stays at or above the no-loss floor. It excludes items with an active Black Friday sale and items changed by PR #41.

This is a one-off. Do not add these files to `.cpanel.yml` or the deploy hook.

## Safety checks at run time (`compraise1122_precheck.php`)
A SKU is skipped and logged if any of these is true:
- it is not found;
- its live price no longer equals `expected_current_price`;
- the new price would not be a raise;
- a sale is active now.

Before any change, the job writes a JSONL backup and a rollback CSV to `storage/app/sale-backups/compraise1122-*`. Then it runs a dry run, the live `prices:apply`, `optimize:clear` and `merchant:feed-check --rebuild`.

## After this PR is merged (autodeploy pulls main within about 5 minutes)
1. Check `~/autodeploy.log` and confirm the server is at the merge commit.
2. Add this one-off every-minute cron in cPanel. Leave the regular crons in place.

```
* * * * * [ -e ~/compraise1122.lock ] || (touch ~/compraise1122.lock; md5sum /home/urbanzdc/urbanfocus/ops/compraise1122/compraise1122_apply.sh | grep -q '^e700bc4894e2edeff798626ecbdc8919 ' && bash /home/urbanzdc/urbanfocus/ops/compraise1122/compraise1122_apply.sh > ~/compraise1122.log 2>&1)
```

3. Wait for a final `END` line in `~/compraise1122.log`. Check `passed=` and the skips list.
4. Delete this one-off cron only. To retry, remove `~/compraise1122.lock` first.
5. Confirm `git status` in `~/urbanfocus` shows no tracked changes.

## Rollback
Run `php artisan prices:apply storage/app/sale-backups/compraise1122-rollback-<stamp>.csv`, then `optimize:clear` and `merchant:feed-check --rebuild`, as a one-off cron.
