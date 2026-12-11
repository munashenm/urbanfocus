<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

/**
 * Absolute minimum VAT-inclusive selling price.
 *
 * Minimum gross profit is 5% of the amount left after the payment fee
 * (and the shipping allowance, once the price is above the free-shipping
 * threshold), measured against VAT-inclusive cost:
 *
 *   base = cost_ex_vat * (1 + VAT) / (1 - 0.05)
 *   P * (1 - fee%) - R1 [- shipping] >= base
 *
 * Rounded up to the next cent so the price never lands under that base.
 * Supplier costs are not written to the log context.
 */
class PriceFloor
{
    public function vatRate(): float
    {
        return (float) config('pricing.floor.vat', 0.15);
    }

    public function minGrossProfit(): float
    {
        $gp = (float) config('pricing.floor.min_gross_profit', 0.05);

        return ($gp > 0 && $gp < 1) ? $gp : 0.05;
    }

    public function feeRate(): float
    {
        $percent = (float) config('pricing.floor.payment_fee_percent', config('pricing.payment_fee_percent', 3.9));
        $rate = $percent > 1 ? $percent / 100 : $percent;

        return ($rate > 0 && $rate < 1) ? $rate : 0.039;
    }

    public function feeFixed(): float
    {
        return (float) config('pricing.floor.payment_fee_fixed', 1);
    }

    public function shippingThreshold(): float
    {
        return (float) config('pricing.floor.shipping_threshold', 1500);
    }

    /** R201 once the pre-shipping price is above R1,500 (the higher of the R200/R201 allowances already in the supplier formulas). */
    public function shippingAllowance(): float
    {
        return (float) config('pricing.floor.shipping_allowance', 201);
    }

    /**
     * Minimum VAT-inclusive sell price, or null when the ex-VAT cost is unknown or zero.
     */
    public function minimum(?float $costExVat): ?float
    {
        if ($costExVat === null || $costExVat <= 0) {
            return null;
        }

        $base = $costExVat * (1 + $this->vatRate()) / (1 - $this->minGrossProfit());
        $withoutShip = ($base + $this->feeFixed()) / (1 - $this->feeRate());
        $price = $withoutShip;
        if ($withoutShip > $this->shippingThreshold()) {
            $price = ($base + $this->feeFixed() + $this->shippingAllowance()) / (1 - $this->feeRate());
        }

        return $this->roundUp($price);
    }

    public function roundUp(float $amount): float
    {
        return round(ceil(($amount * 100) - 1e-6) / 100, 2);
    }

    /**
     * Automated writers. Raises a price that is under the floor.
     * When cost is unknown, a proposed decrease is kept at the current price and flagged.
     *
     * @return array{price: float, floor: ?float, clamped: bool, flagged: bool, reason: string}
     */
    public function clamp(float $proposed, ?float $costExVat, ?float $current = null, ?string $sku = null, string $channel = 'sync'): array
    {
        $floor = $this->minimum($costExVat);
        $current = $current ?? 0.0;
        $proposed = round($proposed, 2);

        if ($floor === null) {
            if ($current > 0 && $proposed + 0.009 < $current) {
                $this->log($sku, $channel, $proposed, $current, null, 'kept_unknown_cost');

                return [
                    'price' => round($current, 2),
                    'floor' => null,
                    'clamped' => false,
                    'flagged' => true,
                    'reason' => 'unknown_cost',
                ];
            }

            return [
                'price' => $proposed,
                'floor' => null,
                'clamped' => false,
                'flagged' => false,
                'reason' => 'no_cost',
            ];
        }

        if ($proposed + 0.009 < $floor) {
            $this->log($sku, $channel, $proposed, $floor, $floor, 'clamped');

            return [
                'price' => $floor,
                'floor' => $floor,
                'clamped' => true,
                'flagged' => false,
                'reason' => 'below_floor',
            ];
        }

        return [
            'price' => $proposed,
            'floor' => $floor,
            'clamped' => false,
            'flagged' => false,
            'reason' => 'ok',
        ];
    }

    /**
     * Admin and inbound API. Returns an error message, or null when the price may be saved.
     * The message names the minimum sell price and never the supplier cost.
     */
    public function rejection(float $proposed, ?float $costExVat, ?float $current = null, ?string $sku = null, string $channel = 'admin'): ?string
    {
        $floor = $this->minimum($costExVat);
        if ($floor !== null && $proposed + 0.009 < $floor) {
            $this->log($sku, $channel, $proposed, $floor, $floor, 'rejected');

            return 'Price is below the minimum selling price of R'.number_format($floor, 2, '.', '').' (5% gross profit after VAT, card fees and shipping). Enter at least that price.';
        }

        if ($floor === null && $current !== null && $current > 0 && $proposed + 0.009 < $current) {
            $this->log($sku, $channel, $proposed, $current, null, 'rejected_unknown_cost');

            return 'Cannot lower the price while the ex-VAT supplier cost is missing. Set the supplier cost first, or keep the price at or above R'.number_format($current, 2, '.', '').'.';
        }

        return null;
    }

    /**
     * Ex-VAT cost we are willing to enforce a floor from.
     * supplier_cost_price is authoritative. cost_price is used only for a known
     * supplier feed (those syncs store the feed cost ex-VAT). A back-calculated
     * catalogue cost with no supplier is not treated as a supplier cost.
     */
    public function exVatCost(object $product): ?float
    {
        $supplierCost = (float) ($product->supplier_cost_price ?? 0);
        if ($supplierCost > 0) {
            return round($supplierCost, 2);
        }

        $cost = (float) ($product->cost_price ?? 0);
        if ($cost <= 0) {
            return null;
        }

        $key = $this->supplierKey($product);
        if ($key === null) {
            return null;
        }
        if ($key === 'scoop') {
            return round($cost / (1 + $this->vatRate()), 2);
        }

        return round($cost, 2);
    }

    /**
     * Cost an admin save may be checked against.
     * An unchanged cost_price on a product with no supplier cost is left unverified
     * so editing a curated listing does not invent a floor from a back-calculated cost.
     * A cost the admin actually changes, or a cost on a new product, is ex-VAT.
     */
    public function adminCost(?object $existing, float $submittedCost, bool $costChanged): ?float
    {
        if ($costChanged && $submittedCost > 0) {
            return round($submittedCost, 2);
        }
        if ($existing !== null) {
            $known = $this->exVatCost($existing);
            if ($known !== null && $known > 0) {
                return $known;
            }
        }
        if ($existing === null && $submittedCost > 0) {
            return round($submittedCost, 2);
        }

        return null;
    }

    public function supplierKey(object $product): ?string
    {
        $source = strtolower(trim((string) ($product->import_source ?? '')));
        $name = strtolower(trim((string) ($product->supplier_name ?? '')));
        foreach (['syntech', 'esquire', 'astrum', 'pinnacle', 'miro', 'scoop'] as $key) {
            if ($source === $key || $name === $key) {
                return $key;
            }
        }

        return null;
    }

    /**
     * High prices and known bad listings are reported, not auto-corrected.
     */
    public function outlierReason(object $product, float $price, ?float $floor): ?string
    {
        $sku = strtoupper(trim((string) ($product->sku ?? '')));
        $model = strtoupper(trim((string) ($product->model_number ?? '')));
        $name = strtoupper((string) ($product->name ?? ''));
        foreach ((array) config('pricing.floor.review_tokens', []) as $token) {
            $token = strtoupper(trim((string) $token));
            if ($token === '') {
                continue;
            }
            if ($sku === $token || $model === $token || str_contains($sku, $token) || str_contains($model, $token) || str_contains($name, $token)) {
                return 'manual_review';
            }
        }

        $multiple = (float) config('pricing.floor.outlier_multiple', 2.5);
        if ($floor !== null && $floor > 0 && $multiple > 0 && $price > $multiple * $floor) {
            return 'outlier_multiple';
        }

        return null;
    }

    private function log(?string $sku, string $channel, float $proposed, float $applied, ?float $floor, string $action): void
    {
        Log::warning('price floor', [
            'sku' => $sku,
            'channel' => $channel,
            'action' => $action,
            'proposed' => round($proposed, 2),
            'applied' => round($applied, 2),
            'floor' => $floor !== null ? round($floor, 2) : null,
        ]);
    }
}
