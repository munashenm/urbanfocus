#!/bin/bash
# One-off Urban Focus job (29 Nov 2026): supplier tagging DRY RUN.
# Runs `suppliers:tag` without --apply: reads skus.txt + the cached supplier feeds already on
# the server (+ Astrum catalogue via API, read-only) and writes a CSV report + summary to
# storage/app/reports/. Changes NOTHING in the database. Never prints feed URLs or keys.
# Does not modify .env, .cpanel.yml, or tracked files.
set -euo pipefail
export TZ=Africa/Johannesburg
PHP=/opt/cpanel/ea-php83/root/usr/bin/php
ROOT=/home/urbanzdc/urbanfocus
STAMP=$(date '+%Y%m%d-%H%M%S')

echo "START $(date '+%Y-%m-%d %H:%M:%S %Z')"
cd "$ROOT" || { echo "FAIL: cannot cd to $ROOT"; exit 1; }
git log --oneline -1

echo "== migration status (offers table) =="
$PHP artisan migrate:status 2>/dev/null | grep -E "product_supplier_offers|price_locked_at" || echo "(migrate:status unavailable)"

echo "== local supplier data (counts and ages only) =="
for s in syntech esquire pinnacle astrum miro scoop; do
  d="storage/app/$s"
  n=0; [ -f "$d/skus.txt" ] && n=$(grep -cv '^\s*\(#\|$\)' "$d/skus.txt" || true)
  f=$( [ -f "$d/feed.xml" ] && echo "feed.xml $(( ($(date +%s) - $(stat -c %Y "$d/feed.xml")) / 60 )) min old" || echo "no feed.xml" )
  p=$( [ -f "$d/pricelist.csv" ] && echo "pricelist.csv present" || echo "no pricelist.csv" )
  echo "$s: skus.txt $n lines; $f; $p"
done

echo "== DRY RUN suppliers:tag (no DB writes) =="
$PHP -d memory_limit=768M artisan suppliers:tag --astrum-api --stamp="$STAMP"
echo "---- summary ----"
cat "storage/app/reports/suppliertag-$STAMP-summary.txt"
echo "report csv: storage/app/reports/suppliertag-$STAMP.csv ($(wc -l < "storage/app/reports/suppliertag-$STAMP.csv") lines)"

echo "== git status (must stay clean of tracked changes) =="
git status --short | head -30
echo "END $(date '+%Y-%m-%d %H:%M:%S %Z')"
