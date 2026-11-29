#!/bin/bash
# One-off Urban Focus job (23 Nov 2026): restore floorfix1122 / compraise1122 approved prices
# ONLY where a supplier sync has since lowered the live price below the approved target
# (raise-only; a no-op when nothing was reverted). Regular price only (prices:apply, which
# also sets the manual price lock once the price_locked_at migration has run).
# Reads committed files from ops/restore4142_1123/. Writes the lock (via cron), log,
# working CSVs under $HOME, and a JSONL backup under storage/app/sale-backups
# (gitignored). Does not modify .env, .cpanel.yml, or tracked files.
set -euo pipefail
export TZ=Africa/Johannesburg
PHP=/opt/cpanel/ea-php83/root/usr/bin/php
ROOT=/home/urbanzdc/urbanfocus
JOB_DIR="$ROOT/ops/restore4142_1123"
SRC_CSV="$JOB_DIR/restore4142_1123_targets.csv"
CHECK_PHP="$JOB_DIR/restore4142_1123_precheck.php"
WORK="$HOME/restore4142_1123_work"
RUN_CSV="$WORK/restore4142_1123_passed.csv"
SKIP_FILE="$WORK/restore4142_1123_skips.txt"
STAMP=$(date '+%Y%m%d-%H%M%S')
BACKUP_DIR="$ROOT/storage/app/sale-backups"
BACKUP="$BACKUP_DIR/restore4142_1123-before-$STAMP.jsonl"
ROLLBACK="$BACKUP_DIR/restore4142_1123-rollback-$STAMP.csv"

echo "START $(date '+%Y-%m-%d %H:%M:%S %Z')"
cd "$ROOT" || { echo "FAIL: cannot cd to $ROOT"; exit 1; }
mkdir -p "$WORK" "$BACKUP_DIR"

CSV_MD5='e1ab4994303a21d91bdc3fc3647f79ac'
CHECK_MD5='8ee128b437873946d0fd0c44959c7087'
got_csv=$(md5sum "$SRC_CSV" | awk '{print $1}')
got_check=$(md5sum "$CHECK_PHP" | awk '{print $1}')
if [ "$got_csv" != "$CSV_MD5" ] || [ "$got_check" != "$CHECK_MD5" ]; then
  echo "FAIL: md5 mismatch csv=$got_csv check=$got_check"
  exit 1
fi

echo "== PRECHECK + BACKUP (no costs) =="
$PHP "$CHECK_PHP" "$SRC_CSV" "$RUN_CSV" "$SKIP_FILE" "$BACKUP"
echo "backup: $BACKUP ($(wc -l < "$BACKUP") rows)"
# Rollback CSV (SKU,target_price_incl) = live prices before the change.
$PHP -r '
$in = fopen($argv[1], "r"); $out = fopen($argv[2], "w");
fputcsv($out, ["SKU", "target_price_incl"]);
while (($l = fgets($in)) !== false) { $j = json_decode($l, true); if ($j) fputcsv($out, [$j["sku"], $j["price"]]); }
' "$BACKUP" "$ROLLBACK"
echo "rollback csv: $ROLLBACK"
echo "---- skips ----"
cat "$SKIP_FILE"

if [ "$(wc -l < "$RUN_CSV")" -le 1 ]; then
  echo "Nothing to restore: all approved prices still live; no prices changed."
  echo "END $(date '+%Y-%m-%d %H:%M:%S %Z')"
  exit 0
fi

echo "== DRY RUN =="
$PHP artisan prices:apply "$RUN_CSV" --dry-run
cat storage/app/prices_apply_report.txt
echo "== LIVE =="
$PHP artisan prices:apply "$RUN_CSV"
cp -p storage/app/prices_apply_report.txt "$BACKUP_DIR/restore4142_1123-report-$STAMP.txt"
cat storage/app/prices_apply_report.txt

echo "== cache + feed check =="
$PHP artisan optimize:clear
$PHP -d memory_limit=512M artisan merchant:feed-check --rebuild

got_csv2=$(md5sum "$SRC_CSV" | awk '{print $1}')
got_check2=$(md5sum "$CHECK_PHP" | awk '{print $1}')
if [ "$got_csv2" != "$CSV_MD5" ] || [ "$got_check2" != "$CHECK_MD5" ]; then
  echo "FAIL: committed job files were modified"
  exit 1
fi
echo "== git status (must stay clean of tracked changes) =="
git status --short | head -30
git log --oneline -1
echo "END $(date '+%Y-%m-%d %H:%M:%S %Z')"
