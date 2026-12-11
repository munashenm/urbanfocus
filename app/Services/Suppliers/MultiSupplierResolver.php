<?php

namespace App\Services\Suppliers;

use App\Services\AstrumApi;
use App\Services\PriceFloor;
use App\Support\ManualPriceLock;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Pure decision step for one multi-supplier product (no DB). Approved rule (29 Nov 2026):
 *  - An offer counts only if stock >= 1 and its feed was updated within fresh_hours (24h).
 *  - Preferred (order) supplier = cheapest counting offer with a known ex-VAT cost; equal
 *    costs go to the earlier supplier in suppliers.multi.preference. With no known cost,
 *    the first counting offer in preference order is preferred (stock only).
 *  - Effective cost = the preferred offer's cost.
 *  - Selling price = tiers on that cost (AstrumApi::tieredPrice: 20% <R500, 15% R500-R5,000,
 *    10% >R5,000, R201 shipping over R1,500, rounded up to R10 / R1, never below the 8%
 *    no-loss price), and never lowering a price_locked_at manual price. With
 *    suppliers.multi.raise_only (default true) it never lowers ANY current price.
 *  - In stock when any counting offer exists; stock quantity = sum of counting offers.
 *  - Black Friday items and products on sale are left untouched.
 *  - Conflicts are reported, not resolved silently: when the cheapest supplier is one whose
 *    prices we do not follow (Pinnacle stock-only, Esquire while its basis is unconfirmed,
 *    MiRO/Scoop with no sync) the price is kept and flagged.
 */
class MultiSupplierResolver
{
    /**
     * @param  object  $p  price, sale_price, cost_price, stock_quantity, in_stock, price_locked_at
     * @param  list<array{supplier:string,cost_excl:?float,stock_qty:?int,feed_updated_at:mixed}>  $offers
     * @param  array<string,array>  $configs  config('suppliers.sources')
     */
    public function resolve(object $p, array $offers, CarbonInterface $now, bool $blackFriday, array $configs, array $multi): array
    {
        $freshH = (int) ($multi['fresh_hours'] ?? 24);
        $minStock = (int) ($multi['min_stock'] ?? 1);
        $pref = array_flip(array_values($multi['preference'] ?? []));
        $current = (float) ($p->price ?? 0);

        $fresh = [];
        foreach ($offers as $o) {
            $ts = $o['feed_updated_at'] ?? null;
            $ts = $ts instanceof CarbonInterface ? $ts : ($ts ? Carbon::parse($ts) : null);
            if ($ts !== null && $ts->greaterThanOrEqualTo($now->copy()->subHours($freshH)) && $o['stock_qty'] !== null) {
                $fresh[] = $o;
            }
        }
        $counting = array_values(array_filter($fresh, fn ($o) => (int) $o['stock_qty'] >= $minStock));
        $rank = fn ($o) => $pref[$o['supplier']] ?? 999;
        $priced = array_values(array_filter($counting, fn ($o) => ($o['cost_excl'] ?? 0) > 0));
        usort($priced, fn ($a, $b) => [(float) $a['cost_excl'], $rank($a)] <=> [(float) $b['cost_excl'], $rank($b)]);
        $byPref = $counting;
        usort($byPref, fn ($a, $b) => $rank($a) <=> $rank($b));
        $preferred = $priced[0] ?? $byPref[0] ?? null;

        $out = [
            'offers' => count($offers), 'fresh' => count($fresh), 'counting' => count($counting),
            'preferred_supplier' => $preferred['supplier'] ?? null,
            'effective_cost' => ($priced[0]['cost_excl'] ?? null) !== null ? (float) $priced[0]['cost_excl'] : null,
            'new_in_stock' => (bool) $p->in_stock, 'new_stock_qty' => (int) $p->stock_quantity,
            'new_price' => $current, 'target_price' => null, 'price_note' => '', 'stock_note' => '', 'skip' => null,
        ];

        if ($blackFriday) {
            $out['skip'] = 'black_friday';

            return $out;
        }

        // Stock: only decided when at least one fresh offer exists (all stale = leave alone).
        if ($fresh === []) {
            $out['stock_note'] = 'no_fresh_offers';
        } else {
            $out['new_in_stock'] = $counting !== [];
            $out['new_stock_qty'] = array_sum(array_map(fn ($o) => (int) $o['stock_qty'], $counting));
        }

        // Price
        if ($p->sale_price !== null && (float) $p->sale_price > 0) {
            $out['price_note'] = 'on_sale';
        } elseif ($out['effective_cost'] === null) {
            $out['price_note'] = 'no_fresh_cost';
        } elseif (! ($configs[$priced[0]['supplier']]['reprices'] ?? false)) {
            $out['price_note'] = 'conflict_cheapest_is_stock_only:'.$priced[0]['supplier'];
            $out['target_price'] = (float) AstrumApi::tieredPrice($out['effective_cost'])['price'];
        } else {
            $target = (float) AstrumApi::tieredPrice($out['effective_cost'])['price'];
            $out['target_price'] = $target;
            $guarded = ManualPriceLock::guard($p, $target);
            if ($guarded !== $target) {
                $out['price_note'] = 'manual_lock_kept';
            } elseif (($multi['raise_only'] ?? true) && $current > 0 && $target < $current) {
                $guarded = $current; // decision 4: raises only, never cut a current price
                $out['price_note'] = 'raise_only_kept';
            }
            $absolute = app(PriceFloor::class)->minimum((float) $out['effective_cost']);
            if ($absolute !== null && $guarded < $absolute) {
                $guarded = $absolute;
                $out['price_note'] = 'raised_to_no_loss_floor';
            }
            $max = (float) ($multi['max_price_change'] ?? 0.40);
            if ($current > 0 && abs($guarded - $current) / $current > $max) {
                $out['price_note'] = 'held_big_change';
            } else {
                $out['new_price'] = $guarded;
            }
        }

        return $out;
    }
}
