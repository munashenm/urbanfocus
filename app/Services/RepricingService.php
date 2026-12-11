<?php

namespace App\Services;

use App\Console\Commands\SyncEsquireStock;
use App\Console\Commands\SyncSyntechStock;
use App\Models\Product;
use App\Support\ManualPriceLock;

/**
 * Controlled reprice from the current supplier cost.
 * Uses the existing tier formula for that supplier, may lower, never goes under
 * the no-loss floor, and does not auto-fix outliers.
 */
class RepricingService
{
    public function __construct(
        private PriceFloor $floor,
        private ProductPricingService $pricing,
    ) {}

    /**
     * @return array{sku: string, old: float, new: float, floor: float|string, reason: string, apply: bool}
     */
    public function plan(object $product, bool $includeLocked = false, bool $force = false): array
    {
        $sku = (string) ($product->sku ?? '');
        $old = round((float) ($product->price ?? 0), 2);
        $cost = $this->floor->exVatCost($product);
        $floor = $this->floor->minimum($cost);
        $row = [
            'sku' => $sku,
            'old' => $old,
            'new' => $old,
            'floor' => $floor ?? '',
            'reason' => 'unchanged',
            'apply' => false,
        ];

        if ($floor === null) {
            $row['reason'] = 'unknown_cost';

            return $row;
        }

        if ($old + 0.009 < $floor) {
            $row['new'] = $floor;
            $row['reason'] = 'below_floor';
            $row['apply'] = true;

            return $row;
        }

        $sale = (float) ($product->sale_price ?? 0);
        if ($sale > 0 && $sale + 0.009 < $floor) {
            $row['new'] = $old;
            $row['reason'] = 'sale_below_floor';
            $row['apply'] = true;

            return $row;
        }

        $outlier = $this->floor->outlierReason($product, $old, $floor);
        if ($outlier !== null) {
            $row['reason'] = $outlier;

            return $row;
        }

        $supplier = $this->floor->supplierKey($product);
        if (in_array($supplier, ['pinnacle', 'miro'], true)) {
            $row['reason'] = 'stock_only';

            return $row;
        }

        [$target, $basis] = $this->target($product, (float) $cost, $supplier);
        if ($target === null || $target <= 0) {
            $row['reason'] = 'no_formula';

            return $row;
        }

        $target = max(round($target, 2), $floor);
        if (ManualPriceLock::isLocked($product) && ! $includeLocked && $target + 0.009 < $old) {
            $row['reason'] = 'locked';

            return $row;
        }

        $maxDrop = (float) config('pricing.floor.max_drop', 0.15);
        if (! $force && $old > 0 && $target + 0.009 < $old && ($old - $target) / $old > $maxDrop + 1e-9) {
            $capped = $this->floor->roundUp($old * (1 - $maxDrop));
            if ($capped < $floor) {
                $capped = $floor;
            }
            $row['new'] = $capped;
            $row['reason'] = 'drop_capped';
            $row['apply'] = abs($capped - $old) >= 0.01;

            return $row;
        }

        $row['new'] = $target;
        $row['reason'] = $basis;
        $row['apply'] = abs($target - $old) >= 0.01;

        return $row;
    }

    /**
     * @return array{0: ?float, 1: string}
     */
    public function target(object $product, float $cost, ?string $supplier): array
    {
        $brand = (string) ($product->brand ?? '');
        $name = (string) ($product->name ?? '');

        if ($supplier === 'syntech') {
            $tier = app(SyncSyntechStock::class)->tier('', '', $brand);

            return [app(SyncSyntechStock::class)->floorPrice($cost, $tier, 0.0), 'syntech_tier'];
        }

        if ($supplier === 'esquire') {
            $tier = app(SyncEsquireStock::class)->tier($name, '', $brand);

            return [app(SyncEsquireStock::class)->floorPrice($cost, $tier), 'esquire_tier'];
        }

        if ($supplier === 'astrum') {
            return [(float) AstrumApi::tieredPrice($cost)['price'], 'astrum_tier'];
        }

        if ($supplier === null) {
            return [null, 'no_formula'];
        }

        $productModel = $product instanceof Product ? $product : null;
        $retail = $this->pricing->retailPrice($this->pricing->costWithVat($cost), $productModel, [
            'name' => $name,
            'brand' => $brand,
        ]);

        return [$retail > 0 ? $retail : null, 'retail_markup'];
    }
}
