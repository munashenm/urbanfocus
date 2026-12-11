<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\RepricingService;
use App\Support\CatalogCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Recompute selling prices from the current supplier cost.
 * Dry-run unless --apply is passed. Never goes under the no-loss floor.
 * Locked prices are not lowered unless --include-locked. A single run will not
 * drop a price by more than pricing.floor.max_drop unless --force.
 * Outliers are listed for review and left unchanged.
 */
class RepriceProducts extends Command
{
    protected $signature = 'prices:reprice
        {--dry-run : Report only (this is the default)}
        {--apply : Write the planned prices}
        {--include-locked : Allow lowering products with price_locked_at}
        {--force : Ignore the single-run drop cap}
        {--sku= : Limit to one SKU}';

    protected $description = 'Reprice from supplier cost (dry-run unless --apply), never below the no-loss floor';

    public function handle(RepricingService $repricing): int
    {
        $apply = (bool) $this->option('apply') && ! (bool) $this->option('dry-run');
        $includeLocked = (bool) $this->option('include-locked');
        $force = (bool) $this->option('force');
        $only = trim((string) $this->option('sku'));

        $rows = [];
        $counts = ['checked' => 0, 'would_change' => 0, 'applied' => 0];
        $query = Product::query()->orderBy('id');
        if ($only !== '') {
            $query->where('sku', $only);
        }

        $query->chunkById(200, function ($products) use ($repricing, $apply, $includeLocked, $force, &$rows, &$counts) {
            foreach ($products as $product) {
                $counts['checked']++;
                $plan = $repricing->plan($product, $includeLocked, $force);
                if ($plan['apply'] || ! in_array($plan['reason'], ['unchanged', 'unknown_cost'], true)) {
                    $rows[] = [
                        $plan['sku'],
                        number_format((float) $plan['old'], 2, '.', ''),
                        number_format((float) $plan['new'], 2, '.', ''),
                        $plan['floor'] === '' ? '' : number_format((float) $plan['floor'], 2, '.', ''),
                        $plan['reason'],
                    ];
                }
                if (! $plan['apply']) {
                    continue;
                }
                $counts['would_change']++;
                if ($apply) {
                    $update = ['price' => $plan['new']];
                    if ($plan['reason'] === 'sale_below_floor') {
                        $update = ['sale_price' => null];
                    } elseif ($product->sale_price && (float) $product->sale_price >= (float) $plan['new']) {
                        $update['sale_price'] = null;
                    }
                    Product::whereKey($product->id)->update($update);
                    $counts['applied']++;
                }
            }
        });

        $path = $this->writeCsv($rows);
        if ($apply && $counts['applied'] > 0) {
            CatalogCache::forgetAfterSync();
        }
        $line = ($apply ? '[APPLY] ' : '[DRY RUN] ').'prices:reprice '.json_encode($counts).' report='.$path;
        $this->info($line);
        Log::info($line);

        return self::SUCCESS;
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: string}>  $rows
     */
    private function writeCsv(array $rows): string
    {
        $dir = storage_path('app/reports');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $path = $dir.'/reprice-'.now()->format('Ymd-His').'.csv';
        $fh = fopen($path, 'w');
        fputcsv($fh, ['sku', 'old', 'new', 'floor', 'reason']);
        foreach ($rows as $row) {
            fputcsv($fh, $row);
        }
        fclose($fh);

        return $path;
    }
}
