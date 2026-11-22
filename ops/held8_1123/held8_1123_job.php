<?php
// One-off held8_1123 job. Prints no costs or supplier prices.
// Modes:
//   precheck  IN.csv PRICES_OUT.csv SKIPS.txt BACKUP.jsonl   -> checks + backup, writes prices CSV for prices:apply
//   oos       IN.csv SKIPS.txt [--dry-run]                    -> sync holds (comment SKU out of supplier skus.txt) + mark OOS
//   restore   BACKUP.jsonl                                      -> restore stock/price fields from the backup (rollback)
use App\Models\Product;
use App\Services\CatalogOosPolicy;
use Illuminate\Support\Facades\Schema;

require '/home/urbanzdc/urbanfocus/vendor/autoload.php';
$app = require '/home/urbanzdc/urbanfocus/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$mode = $argv[1] ?? '';
$SUPPLIERS = ['pinnacle', 'syntech', 'esquire', 'astrum'];
$FIELDS = ['id', 'sku', 'price', 'sale_price', 'sale_starts_at', 'sale_ends_at', 'stock_quantity', 'in_stock', 'manage_stock', 'is_oos_listable', 'supplier_name'];

function readRows(string $path): array
{
    $fh = fopen($path, 'rb');
    $h = array_map(fn ($c) => strtolower(trim((string) $c, " \t\n\r\0\x0B\xEF\xBB\xBF")), fgetcsv($fh) ?: []);
    $rows = [];
    while (($l = fgetcsv($fh)) !== false) {
        if ($l === [null] || $l === []) {
            continue;
        }
        $r = [];
        foreach ($h as $i => $k) {
            $r[$k] = trim((string) ($l[$i] ?? ''));
        }
        $rows[] = $r;
    }
    fclose($fh);

    return $rows;
}

function saleActive($p): bool
{
    $now = now();

    return $p->sale_price !== null && (float) $p->sale_price > 0
        && ($p->sale_starts_at === null || $p->sale_starts_at->lte($now))
        && ($p->sale_ends_at === null || $p->sale_ends_at->gte($now));
}

function check(array $r, &$p): ?string
{
    $p = Product::query()->where('sku', $r['sku'])->first();
    if (! $p) {
        return 'not_found';
    }
    if (saleActive($p)) {
        return 'sale_active sale='.$p->sale_price;
    }
    if (abs((float) $p->price - (float) $r['expected_current_price']) >= 0.01) {
        return sprintf('price_changed live=%s expected=%s', $p->price, $r['expected_current_price']);
    }
    if (str_starts_with($r['action'], 'price') && (float) $r['target_price_incl'] <= (float) $p->price) {
        return 'not_a_raise';
    }

    return null;
}

if ($mode === 'precheck') {
    [, , $in, $pricesOut, $skipPath, $backupPath] = $argv;
    $out = fopen($pricesOut, 'w');
    fputcsv($out, ['SKU', 'target_price_incl']);
    $bk = fopen($backupPath, 'w');
    $skips = [];
    foreach (readRows($in) as $r) {
        $why = check($r, $p);
        if ($p) {
            $row = [];
            foreach ($GLOBALS['FIELDS'] as $f) {
                $v = $p->{$f} ?? null;
                $row[$f] = $v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i:s') : $v;
            }
            $row['action'] = $r['action'];
            $row['backed_up_at'] = now()->toDateTimeString();
            fwrite($bk, json_encode($row)."\n");
        }
        if ($why) {
            $skips[] = $r['sku'].' SKIP '.$why;
            echo $r['sku']." SKIP $why\n";
            continue;
        }
        echo sprintf("%s PASS action=%s live=%s target=%s supplier_name=%s in_stock=%d qty=%d\n",
            $r['sku'], $r['action'], $p->price, $r['target_price_incl'] ?: '-', $p->supplier_name ?: '-', (int) $p->in_stock, (int) $p->stock_quantity);
        if (str_starts_with($r['action'], 'price')) {
            fputcsv($out, [$r['sku'], number_format((float) $r['target_price_incl'], 2, '.', '')]);
        }
    }
    fclose($out);
    fclose($bk);
    file_put_contents($skipPath, $skips === [] ? "none\n" : implode("\n", $skips)."\n");
    exit(0);
}

if ($mode === 'oos') {
    [, , $in, $skipPath] = $argv;
    $dry = in_array('--dry-run', $argv, true);
    $skipped = array_map(fn ($l) => strtoupper(trim(explode(' SKIP', $l)[0])), file($skipPath, FILE_IGNORE_NEW_LINES));
    $targets = [];
    foreach (readRows($in) as $r) {
        if (str_ends_with($r['action'], 'oos') && ! in_array(strtoupper($r['sku']), $skipped, true)) {
            $targets[strtoupper($r['sku'])] = $r['sku'];
        }
    }
    echo ($dry ? '[DRY RUN] ' : '').'OOS targets: '.implode(', ', $targets)."\n";
    // Hold every supplier sync lock so no sync runs mid-change (syncs exit quietly when locked).
    $locks = [];
    foreach ($GLOBALS['SUPPLIERS'] as $s) {
        $dir = storage_path("app/$s");
        if (! is_dir($dir)) {
            continue;
        }
        $fh = fopen("$dir/sync.lock", 'c');
        $t = 0;
        while (! flock($fh, LOCK_EX | LOCK_NB)) {
            if (++$t > 600) {
                echo "FAIL: $s sync lock busy for 10 min\n";
                exit(1);
            }
            sleep(1);
        }
        $locks[] = $fh;
    }
    // 1. Sync hold: comment the SKU out of each supplier skus.txt (existing mechanism: pinnacle/astrum skip '#' lines;
    //    syntech/esquire read '# held8_1123 SKU' as a non-matching SKU). Backup first.
    $stamp = date('Ymd-His');
    foreach ($GLOBALS['SUPPLIERS'] as $s) {
        $f = storage_path("app/$s/skus.txt");
        if (! is_file($f)) {
            echo "$s: no skus.txt\n";
            continue;
        }
        $lines = file($f, FILE_IGNORE_NEW_LINES);
        $hits = [];
        foreach ($lines as $i => $line) {
            if (str_starts_with(ltrim($line), '#')) {
                continue;
            }
            $sku = strtoupper(trim(explode("\t", rtrim($line, "\r"))[0]));
            if (isset($targets[$sku])) {
                $hits[] = $targets[$sku];
                $lines[$i] = '# held8_1123 '.$line;
            }
        }
        echo "$s skus.txt: ".($hits ? 'hold '.implode(', ', $hits) : 'none listed')."\n";
        if ($hits && ! $dry) {
            copy($f, "$f.bak_held8_1123_$stamp");
            file_put_contents($f, implode("\n", $lines)."\n", LOCK_EX);
        }
    }
    // 2. Mark out of stock (query builder like the syncs). Keep visible when the OOS policy allows it.
    $hasListable = Schema::hasColumn('products', 'is_oos_listable');
    foreach ($targets as $sku) {
        $p = Product::query()->where('sku', $sku)->first();
        $eligible = CatalogOosPolicy::isEligible($p);
        $upd = ['stock_quantity' => 0, 'in_stock' => false, 'manage_stock' => true];
        if ($hasListable) {
            $upd['is_oos_listable'] = $eligible;
        }
        $sn = strtolower((string) $p->supplier_name);
        $warn = (str_contains($sn, 'syntech') || str_contains($sn, 'esquire'))
            ? " WARN supplier_name={$p->supplier_name}: that sync also selects by supplier_name and may set stock again"
            : '';
        echo sprintf("%s%s -> OOS visible=%s%s\n", $dry ? '[DRY RUN] ' : '', $sku, $eligible ? 'yes' : 'NO (fails OOS listing policy)', $warn);
        if (! $dry) {
            Product::whereKey($p->id)->update($upd);
        }
    }
    foreach ($locks as $fh) {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
    exit(0);
}

if ($mode === 'restore') {
    $bk = $argv[2];
    foreach (file($bk, FILE_IGNORE_NEW_LINES) as $l) {
        $j = json_decode($l, true);
        if (! $j) {
            continue;
        }
        $upd = ['price' => $j['price'], 'stock_quantity' => $j['stock_quantity'], 'in_stock' => $j['in_stock'], 'manage_stock' => $j['manage_stock']];
        if (array_key_exists('is_oos_listable', $j) && $j['is_oos_listable'] !== null) {
            $upd['is_oos_listable'] = $j['is_oos_listable'];
        }
        Product::whereKey($j['id'])->update($upd);
        echo "restored {$j['sku']}\n";
    }
    echo "Restore skus.txt from storage/app/<supplier>/skus.txt.bak_held8_1123_<stamp> if needed.\n";
    exit(0);
}

fwrite(STDERR, "usage: held8_1123_job.php precheck|oos|restore ...\n");
exit(1);
