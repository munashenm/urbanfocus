# Below-floor price fix, 22 Nov 2026 (one-off)

This job raises the regular price (`products.price`) of 54 in-stock products. Each one currently sells below the ~8% no-loss price on the latest supplier cost. The new price follows the tiered-margin rule: 20% under R500, 15% from R500 to R5,000, and 10% above R5,000, never below the no-loss floor. R201 shipping is included when the price is over R1,500, and prices are rounded up to R10.

None of the 54 is on a Black Friday special. The job only touches the price column, using the existing `prices:apply` command.

This is a one-off. Do not add these files to `.cpanel.yml` or the deploy hook.

## Safety checks at run time (`floorfix1122_precheck.php`)
A SKU is skipped and logged if any of these is true:
- it is not found;
- its live price no longer equals `expected_current_price` (for example, a sync changed it);
- the new price would not be a raise;
- a sale is active now.

Before any change, the job writes a JSONL backup of the live price fields for all 54 to `storage/app/sale-backups/floorfix1122-before-<stamp>.jsonl`. It also writes a rollback CSV (`floorfix1122-rollback-<stamp>.csv`) in the same folder. Then it runs a dry run, the live `prices:apply`, `optimize:clear` and `merchant:feed-check --rebuild`.

## After this PR is merged (autodeploy pulls main within about 5 minutes)
1. Check `~/autodeploy.log` and confirm the server is at the merge commit.
2. Add this one-off every-minute cron in cPanel. Leave the regular crons in place.

```
* * * * * [ -e ~/floorfix1122.lock ] || (touch ~/floorfix1122.lock; md5sum /home/urbanzdc/urbanfocus/ops/floorfix1122/floorfix1122_apply.sh | grep -q '^f436f641867aa15180ddd40961062e88 ' && bash /home/urbanzdc/urbanfocus/ops/floorfix1122/floorfix1122_apply.sh > ~/floorfix1122.log 2>&1)
```

3. Wait for a final `END` line in `~/floorfix1122.log`. Check `passed=` and the skips list.
4. Delete this one-off cron only. To retry a failed run, remove `~/floorfix1122.lock` first, then add the cron again.
5. Confirm `git status` in `~/urbanfocus` shows no tracked changes; autodeploy aborts on a dirty tree.

## Rollback
Run `php artisan prices:apply storage/app/sale-backups/floorfix1122-rollback-<stamp>.csv`, then `optimize:clear` and `merchant:feed-check --rebuild`, as a one-off cron in the same pattern.

## Note
TUF-GAMING-B860M-PLUS-WIFI and NW102-20159 are costed from Syntech. If they are in the Syntech sync list, `syntech:sync` may later set its own (higher, 30%-profit) price. That keeps them above the floor.
