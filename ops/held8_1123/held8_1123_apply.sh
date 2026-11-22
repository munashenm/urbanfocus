#!/bin/bash
# One-off Urban Focus job (23 Nov 2026): the 8 held-back items.
#  - price raises: 910202 -> 470, DS-K4H258S -> 470, EAP215-BRIDGE-KIT -> 2550 (prices:apply)
#  - out of stock but visible (quote/ETA): EAP215-BRIDGE-KIT, ARCHER MR402, 02355NCG,
#    UA-HUB-GATE, UF-WIFI6, E1504TA-N82B0W; supplier-sync hold by commenting the SKU out of
#    storage/app/{pinnacle,syntech,esquire,astrum}/skus.txt (backups kept beside each file).
# Writes the lock (via cron), log, working files under $HOME, backups under
# storage/app/sale-backups and storage/app/<supplier>/ (gitignored). No .env or tracked-file edits.
set -euo pipefail
export TZ=Africa/Johannesburg
PHP=/opt/cpanel/ea-php83/root/usr/bin/php
ROOT=/home/urbanzdc/urbanfocus
JOB_DIR="$ROOT/ops/held8_1123"
SRC_CSV="$JOB_DIR/held8_1123_items.csv"
JOB_PHP="$JOB_DIR/held8_1123_job.php"
WORK="$HOME/held8_1123_work"
RUN_CSV="$WORK/held8_1123_prices_passed.csv"
SKIP_FILE="$WORK/held8_1123_skips.txt"
STAMP=$(date '+%Y%m%d-%H%M%S')
BACKUP_DIR="$ROOT/storage/app/sale-backups"
BACKUP="$BACKUP_DIR/held8_1123-before-$STAMP.jsonl"
ROLLBACK="$BACKUP_DIR/held8_1123-rollback-prices-$STAMP.csv"

echo "START $(date '+%Y-%m-%d %H:%M:%S %Z')"
cd "$ROOT" || { echo "FAIL: cannot cd to $ROOT"; exit 1; }
mkdir -p "$WORK" "$BACKUP_DIR"

CSV_MD5='7bfecf7e89f09d7376d1185c096d9ab7'
JOB_MD5='2c117d5fa6c23c51851c39b473f9a8d0'
got_csv=$(md5sum "$SRC_CSV" | awk '{print $1}')
got_job=$(md5sum "$JOB_PHP" | awk '{print $1}')
if [ "$got_csv" != "$CSV_MD5" ] || [ "$got_job" != "$JOB_MD5" ]; then
  echo "FAIL: md5 mismatch csv=$got_csv job=$got_job"
  exit 1
fi

echo "== PRECHECK + BACKUP (no costs) =="
$PHP "$JOB_PHP" precheck "$SRC_CSV" "$RUN_CSV" "$SKIP_FILE" "$BACKUP"
echo "backup: $BACKUP ($(wc -l < "$BACKUP") rows)"
$PHP -r '
$in = fopen($argv[1], "r"); $out = fopen($argv[2], "w");
fputcsv($out, ["SKU", "target_price_incl"]);
while (($l = fgets($in)) !== false) { $j = json_decode($l, true); if ($j) fputcsv($out, [$j["sku"], $j["price"]]); }
' "$BACKUP" "$ROLLBACK"
echo "rollback prices csv: $ROLLBACK"
echo "rollback stock: $PHP $JOB_PHP restore $BACKUP  (+ copy back skus.txt.bak_held8_1123_* listed below)"
echo "---- skips ----"
cat "$SKIP_FILE"

echo "== DRY RUN (prices) =="
if [ "$(wc -l < "$RUN_CSV")" -gt 1 ]; then
  $PHP artisan prices:apply "$RUN_CSV" --dry-run
  cat storage/app/prices_apply_report.txt
fi
echo "== DRY RUN (sync hold + OOS) =="
$PHP "$JOB_PHP" oos "$SRC_CSV" "$SKIP_FILE" --dry-run

echo "== LIVE (prices) =="
if [ "$(wc -l < "$RUN_CSV")" -gt 1 ]; then
  $PHP artisan prices:apply "$RUN_CSV"
  cp -p storage/app/prices_apply_report.txt "$BACKUP_DIR/held8_1123-report-$STAMP.txt"
  cat storage/app/prices_apply_report.txt
else
  echo "no price rows passed"
fi
echo "== LIVE (sync hold + OOS) =="
$PHP "$JOB_PHP" oos "$SRC_CSV" "$SKIP_FILE"
ls -1 storage/app/*/skus.txt.bak_held8_1123_* 2>/dev/null || echo "no skus.txt changed"

echo "== cache + feed check =="
$PHP artisan optimize:clear
$PHP -d memory_limit=512M artisan merchant:feed-check --rebuild

got_csv2=$(md5sum "$SRC_CSV" | awk '{print $1}')
got_job2=$(md5sum "$JOB_PHP" | awk '{print $1}')
if [ "$got_csv2" != "$CSV_MD5" ] || [ "$got_job2" != "$JOB_MD5" ]; then
  echo "FAIL: committed job files were modified"
  exit 1
fi
echo "== git status (must stay clean of tracked changes) =="
git status --short | head -30
git log --oneline -1
echo "END $(date '+%Y-%m-%d %H:%M:%S %Z')"
