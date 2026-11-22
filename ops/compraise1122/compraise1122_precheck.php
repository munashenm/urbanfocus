<?php
// Pre-check for the compraise1122 competitor-based price raise. Prints no costs or supplier names.
// For each CSV row it keeps the SKU only if: the product exists, the live price
// still equals expected_current_price, the new price is higher than the live price,
// and no sale is active now. Writes the passed rows (SKU,target_price_incl) and a
// JSONL backup of the live price fields for every found SKU.
use App\Models\Product;

if ($argc < 5) {
    fwrite(STDERR, "usage: compraise1122_precheck.php IN.csv OUT.csv SKIPS.txt BACKUP.jsonl\n");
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
$iOld = array_search('expected_current_price', $header, true);
if ($iSku === false || $iNew === false || $iOld === false) {
    fwrite(STDERR, "bad header\n");
    exit(1);
}

$out = fopen($outPath, 'w');
fputcsv($out, ['SKU', 'target_price_incl']);
$bk = fopen($backupPath, 'w');
$skips = [];
$pass = 0;
$now = now();

while (($row = fgetcsv($fh)) !== false) {
    if ($row === [null] || $row === []) {
        continue;
    }
    $sku = trim((string) ($row[$iSku] ?? ''));
    $new = (float) ($row[$iNew] ?? 0);
    $expected = (float) ($row[$iOld] ?? 0);
    $p = Product::query()->where('sku', $sku)->first();
    if (! $p) {
        $skips[] = "$sku SKIP not_found";
        continue;
    }
    fwrite($bk, json_encode([
        'id' => $p->id, 'sku' => $p->sku, 'price' => $p->price, 'sale_price' => $p->sale_price,
        'sale_starts_at' => optional($p->sale_starts_at)->toDateTimeString(),
        'sale_ends_at' => optional($p->sale_ends_at)->toDateTimeString(),
        'in_stock' => $p->in_stock, 'backed_up_at' => $now->toDateTimeString(),
    ])."\n");
    $live = (float) $p->price;
    $saleActive = $p->sale_price !== null && (float) $p->sale_price > 0
        && ($p->sale_starts_at === null || $p->sale_starts_at->lte($now))
        && ($p->sale_ends_at === null || $p->sale_ends_at->gte($now));
    if ($saleActive) {
        $skips[] = sprintf('%s SKIP sale_active sale=%s', $sku, $p->sale_price);
        continue;
    }
    if (abs($live - $expected) >= 0.01) {
        $skips[] = sprintf('%s SKIP price_changed live=%s expected=%s', $sku, $live, $expected);
        continue;
    }
    if ($new <= $live) {
        $skips[] = sprintf('%s SKIP not_a_raise live=%s new=%s', $sku, $live, $new);
        continue;
    }
    fputcsv($out, [$sku, number_format($new, 2, '.', '')]);
    $pass++;
    echo sprintf("%s PASS %s -> %s\n", $sku, $live, $new);
}
fclose($fh);
fclose($out);
fclose($bk);
file_put_contents($skipPath, $skips === [] ? "none\n" : implode("\n", $skips)."\n");
echo "passed=$pass skipped=".count($skips)."\n";
