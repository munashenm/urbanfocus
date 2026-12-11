<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\PriceFloor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Report products whose selling price is under the no-loss floor.
 * --fix raises those prices to the floor. Unknown cost is flagged and not changed.
 * Outliers (price more than 2.5x the floor, or a known bad listing) are reported only.
 */
class LossCheckPrices extends Command
{
    protected $signature = 'prices:loss-check {--fix : Raise below-floor prices to the floor}';

    protected $description = 'Report (and optionally raise) products selling under the 5% no-loss floor';

    public function handle(PriceFloor $floor): int
    {
        $fix = (bool) $this->option('fix');
        $rows = [];
        $counts = ['below_floor' => 0, 'unknown_cost' => 0, 'outlier' => 0, 'fixed' => 0];

        Product::query()->orderBy('id')->chunkById(200, function ($products) use ($floor, $fix, &$rows, &$counts) {
            foreach ($products as $product) {
                $cost = $floor->exVatCost($product);
                $old = round((float) $product->price, 2);
                $sale = (float) ($product->sale_price ?? 0);
                $paying = ($sale > 0 && $sale < $old) ? $sale : $old;
                $minimum = $floor->minimum($cost);
                $sku = (string) $product->sku;

                if ($minimum === null) {
                    $counts['unknown_cost']++;
                    $rows[] = [$sku, $this->money($old), $this->money($old), '', 'unknown_cost'];

                    continue;
                }

                if ($paying + 0.009 < $minimum || $old + 0.009 < $minimum) {
                    $counts['below_floor']++;
                    $rows[] = [$sku, $this->money($old), $this->money($minimum), $this->money($minimum), 'below_floor'];
                    if ($fix) {
                        $update = [];
                        if ($old + 0.009 < $minimum) {
                            $update['price'] = $minimum;
                        }
                        if ($sale > 0 && $sale + 0.009 < $minimum) {
                            $update['sale_price'] = null;
                        }
                        if ($update !== []) {
                            Product::whereKey($product->id)->update($update);
                            $counts['fixed']++;
                        }
                    }

                    continue;
                }

                $outlier = $floor->outlierReason($product, $old, $minimum);
                if ($outlier !== null) {
                    $counts['outlier']++;
                    $rows[] = [$sku, $this->money($old), $this->money($old), $this->money($minimum), $outlier];
                }
            }
        });

        $path = $this->writeCsv($rows);
        $line = ($fix ? '[FIX] ' : '[DRY RUN] ').'prices:loss-check '.json_encode($counts).' report='.$path;
        $this->info($line);
        Log::info($line);

        return self::SUCCESS;
    }

    private function money(float $amount): string
    {
        return number_format($amount, 2, '.', '');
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
        $path = $dir.'/loss-check-'.now()->format('Ymd-His').'.csv';
        $fh = fopen($path, 'w');
        fputcsv($fh, ['sku', 'old', 'new', 'floor', 'reason']);
        foreach ($rows as $row) {
            fputcsv($fh, $row);
        }
        fclose($fh);

        return $path;
    }
}
