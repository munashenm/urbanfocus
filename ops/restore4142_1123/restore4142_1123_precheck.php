<?php
// Pre-check for restore4142_1123: re-apply floorfix1122 / compraise1122 target prices ONLY where a
// later sync lowered the live price below the approved target. Raise-only. Prints no costs.
// A row passes if: the product exists, live price < target, and no sale is active now.
// Writes passed rows (SKU,target_price_incl) and a JSONL backup of every found SKU.
use App\Models\Product;

if ($argc < 5) {
    fwrite(STDERR, "usage: restore4142_1123_precheck.php IN.csv OUT.csv SKIPS.txt BACKUP.jsonl\n");
    exit(1);
}
[$_, $inPath, $outPath, $skipPath, $backupPath] = $argv;

require '/home/urbanzdc/urbanfocus/vendor/autoload.php';
$app = require '/home/urbanzdc/urbanfocus/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$fh = fopen($inPath, 'rb');
$header = array_map(fn ($c) => strtolower(trim((string) $c, " \t\n\r\0\x0B\xEF\xBB\xBF")), fgetcsv($fh) ?: []);
$iSku = array_search('sku', $header, true);
$iNew = array_search('target_price_incl', $header, true);
$out = fopen($outPath, 'w');
fputcsv($out, ['SKU', 'target_price_incl']);
$bk = fopen($backupPath, 'w');
$skips = [];
$pass = $ok = 0;
$now = now();
while (($r = fgetcsv($fh)) !== false) {
    $sku = trim((string) ($r[$iSku] ?? ''));
    $target = (float) ($r[$iNew] ?? 0);
    if ($sku === '' || $target <= 0) {
        continue;
    }
    $p = Product::query()->where('sku', $sku)->first();
    if (! $p) {
        $skips[] = "$sku SKIP not_found";
        continue;
    }
    fwrite($bk, json_encode([
        'id' => $p->id, 'sku' => $p->sku, 'price' => $p->price, 'sale_price' => $p->sale_price,
        'sale_starts_at' => $p->sale_starts_at?->format('Y-m-d H:i:s'), 'sale_ends_at' => $p->sale_ends_at?->format('Y-m-d H:i:s'),
        'in_stock' => $p->in_stock, 'backed_up_at' => $now->toDateTimeString(),
    ])."\n");
    $live = (float) $p->price;
    if ($live >= $target - 0.005) {
        $ok++;
        continue; // still at (or above) the approved price: nothing to restore
    }
    $saleOn = $p->sale_price !== null && (float) $p->sale_price > 0
        && ($p->sale_starts_at === null || $p->sale_starts_at->lte($now))
        && ($p->sale_ends_at === null || $p->sale_ends_at->gte($now));
    if ($saleOn) {
        $skips[] = "$sku SKIP sale_active live=$live target=$target";
        continue;
    }
    fputcsv($out, [$sku, number_format($target, 2, '.', '')]);
    $pass++;
    echo "$sku RESTORE live=$live -> $target\n";
}
fclose($fh);
fclose($out);
fclose($bk);
file_put_contents($skipPath, $skips === [] ? "none\n" : implode("\n", $skips)."\n");
echo "at_or_above_target=$ok restore=$pass skipped=".count($skips)."\n";
