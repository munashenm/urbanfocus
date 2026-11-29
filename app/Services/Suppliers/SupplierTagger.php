<?php

namespace App\Services\Suppliers;

/**
 * Pure planning step for suppliers:tag (no DB, no files). Matches each product
 * against every supplier's skus.txt and cached feed and decides whether its empty
 * supplier_name can be filled.
 *
 * Rules (approved 29 Nov 2026):
 *  - Only blank supplier_name values are filled; an existing tag is never overwritten.
 *  - One supplier matched -> tag it (feed-only matches for suppliers whose sync selects
 *    by supplier_name need --include-feed-only, because tagging would pull the product
 *    into that sync's price updates).
 *  - Several suppliers matched -> nothing is picked arbitrarily. All matches are kept
 *    as offers. The tag is filled only when exactly one of them already manages the
 *    product through its skus.txt (the current sync owner, so nothing changes in
 *    practice); disable with --no-owner.
 *  - A supplier code that matches more than one of our products by a loose key
 *    (normalised code / EAN) is dropped and flagged as a possible duplicate listing.
 */
class SupplierTagger
{
    public const STRONG = 'skus_txt';

    /**
     * @param  iterable<object>  $products  id, sku, supplier_sku, barcode, supplier_name, import_source
     * @param  array<string,array>  $sources  SupplierSources::loadAll()
     * @param  array<string,array>  $configs  config('suppliers.sources')
     * @param  array{owner_wins?:bool, include_feed_only?:bool}  $opt
     */
    public function plan(iterable $products, array $sources, array $configs, array $opt = []): array
    {
        $ownerWins = $opt['owner_wins'] ?? true;
        $feedOnly = $opt['include_feed_only'] ?? false;
        $nameToKey = [];
        foreach ($configs as $key => $cfg) {
            $nameToKey[strtolower($key)] = $key;
            $nameToKey[strtolower((string) ($cfg['name'] ?? $key))] = $key;
        }

        // Pass 1: raw matches per product.
        $matches = [];   // id => [supplier => [matched_by, code, row|null]]
        $byProduct = [];
        $looseHits = []; // "supplier|code" => [product ids] for loose keys
        foreach ($products as $p) {
            $byProduct[$p->id] = $p;
            foreach ($sources as $key => $src) {
                $m = $this->matchOne($p, $src);
                if ($m === null) {
                    continue;
                }
                $matches[$p->id][$key] = $m;
                if (in_array($m[0], ['sku_norm', 'supplier_sku', 'supplier_sku_norm', 'ean'], true)) {
                    $looseHits[$key.'|'.strtoupper($m[1])][] = $p->id;
                }
            }
        }
        // Drop loose matches where one supplier code hits several of our products.
        $dup = [];
        foreach ($looseHits as $k => $ids) {
            if (count($ids) < 2) {
                continue;
            }
            [$key] = explode('|', $k, 2);
            foreach ($ids as $id) {
                unset($matches[$id][$key]);
                $dup[$id][] = $key.' code '.explode('|', $k, 2)[1].' also matches '.(count($ids) - 1).' other product(s)';
            }
        }

        $stats = ['products' => 0, 'already_tagged' => 0, 'blank' => 0, 'tag_single' => 0, 'tag_sync_owner' => 0,
            'multi_untagged' => 0, 'multi_synced_by_several' => 0, 'feed_only_needs_flag' => 0, 'unmatched' => 0,
            'tag_mismatch' => 0, 'dup_candidates' => count($dup), 'offers' => 0];
        $perSupplier = [];
        foreach (array_keys($configs) as $key) {
            $perSupplier[$key] = ['matched' => 0, 'skus_txt' => 0, 'feed' => 0, 'would_tag' => 0, 'multi' => 0];
        }
        $rows = [];
        $tags = [];
        $offers = [];

        foreach ($byProduct as $id => $p) {
            $stats['products']++;
            $ms = $matches[$id] ?? [];
            $current = trim((string) ($p->supplier_name ?? ''));
            $currentKey = $nameToKey[strtolower($current)] ?? null;

            foreach ($ms as $key => [$by, $code, $row]) {
                $perSupplier[$key]['matched']++;
                $perSupplier[$key][$by === self::STRONG ? 'skus_txt' : 'feed']++;
                if (count($ms) > 1) {
                    $perSupplier[$key]['multi']++;
                }
                $offers[] = ['product_id' => $id, 'supplier' => $key, 'supplier_sku' => $row['code'] ?? $code,
                    'matched_by' => $by, 'cost_excl' => $row['cost'] ?? null, 'stock_qty' => $row['stock'] ?? null];
            }
            // Link an existing known tag even when the supplier has no data on this server (e.g. MiRO).
            if ($currentKey !== null && ! isset($ms[$currentKey])) {
                $offers[] = ['product_id' => $id, 'supplier' => $currentKey, 'supplier_sku' => $p->supplier_sku ?: null,
                    'matched_by' => 'tag', 'cost_excl' => null, 'stock_qty' => null];
            }

            $status = null;
            $proposed = null;
            if ($current !== '') {
                $stats['already_tagged']++;
                if ($ms !== [] && ($currentKey === null || ! isset($ms[$currentKey]))) {
                    $stats['tag_mismatch']++;
                    $status = 'tag_mismatch'; // reported only; never overwritten
                } elseif (count($ms) > 1) {
                    $status = 'tagged_multi';
                } else {
                    continue; // nothing to report
                }
            } else {
                $stats['blank']++;
                $owners = array_keys(array_filter($ms, fn ($m) => $m[0] === self::STRONG));
                if ($ms === []) {
                    $status = 'unmatched';
                    $stats['unmatched']++;
                } elseif (count($ms) === 1) {
                    $key = array_key_first($ms);
                    $pullsIn = ($configs[$key]['sync_selects_by_tag'] ?? false) && $ms[$key][0] !== self::STRONG;
                    if ($pullsIn && ! $feedOnly) {
                        $status = 'feed_only_needs_flag';
                        $stats['feed_only_needs_flag']++;
                    } else {
                        $status = 'tag_single';
                        $proposed = $key;
                        $stats['tag_single']++;
                    }
                } else {
                    if (count($owners) > 1) {
                        $stats['multi_synced_by_several']++;
                    }
                    if ($ownerWins && count($owners) === 1) {
                        $status = 'tag_sync_owner';
                        $proposed = $owners[0];
                        $stats['tag_sync_owner']++;
                    } else {
                        $status = count($owners) > 1 ? 'multi_synced_by_several' : 'multi_untagged';
                        $stats['multi_untagged']++;
                    }
                }
            }

            $importSource = null;
            if ($proposed !== null) {
                $perSupplier[$proposed]['would_tag']++;
                $is = $configs[$proposed]['import_source'] ?? null;
                if ($is && trim((string) ($p->import_source ?? '')) === '') {
                    $importSource = $is;
                }
                $tags[$id] = ['supplier_name' => (string) ($configs[$proposed]['name'] ?? $proposed), 'import_source' => $importSource];
            }

            $rows[] = [
                'product_id' => $id,
                'sku' => $p->sku,
                'current_supplier_name' => $current,
                'current_import_source' => (string) ($p->import_source ?? ''),
                'status' => $status,
                'match_count' => count($ms),
                'matches' => implode(';', array_map(fn ($k, $m) => $k.':'.$m[0], array_keys($ms), $ms)),
                'proposed_supplier_name' => $tags[$id]['supplier_name'] ?? '',
                'proposed_import_source' => $importSource ?? '',
                'brings_into_sync' => $proposed !== null && ($configs[$proposed]['sync_selects_by_tag'] ?? false)
                    && ($ms[$proposed][0] ?? '') !== self::STRONG ? $proposed : '',
                'dup_candidate' => implode(' | ', $dup[$id] ?? []),
            ];
        }
        $stats['offers'] = count($offers);

        return ['stats' => $stats, 'per_supplier' => $perSupplier, 'rows' => $rows, 'tags' => $tags, 'offers' => $offers];
    }

    /** @return array{0:string,1:string,2:?array}|null [matched_by, code, feed row] */
    public function matchOne(object $p, array $src): ?array
    {
        $sku = strtoupper(trim((string) $p->sku));
        if ($sku !== '' && array_key_exists($sku, $src['listed'])) {
            $code = $src['listed'][$sku] ?: $sku;

            return [self::STRONG, $code, $src['rows']['exact'][strtoupper($code)] ?? $this->loose($src['rows'], $code)];
        }
        $rows = $src['rows'];
        if ($sku !== '' && isset($rows['exact'][$sku])) {
            return ['sku', $sku, $rows['exact'][$sku]];
        }
        $ssku = strtoupper(trim((string) ($p->supplier_sku ?? '')));
        if ($ssku !== '' && $ssku !== $sku && isset($rows['exact'][$ssku])) {
            return ['supplier_sku', $ssku, $rows['exact'][$ssku]];
        }
        $n = SupplierSources::norm($sku);
        if (strlen($n) >= 4 && ! empty($rows['norm'][$n])) {
            return ['sku_norm', $rows['norm'][$n]['code'], $rows['norm'][$n]];
        }
        $n2 = SupplierSources::norm($ssku);
        if (strlen($n2) >= 4 && $n2 !== $n && ! empty($rows['norm'][$n2])) {
            return ['supplier_sku_norm', $rows['norm'][$n2]['code'], $rows['norm'][$n2]];
        }
        $e = SupplierSources::ean($p->barcode ?? '');
        if ($e !== '' && ! empty($rows['ean'][$e])) {
            return ['ean', $rows['ean'][$e]['code'], $rows['ean'][$e]];
        }

        return null;
    }

    private function loose(array $rows, string $code): ?array
    {
        $n = SupplierSources::norm($code);
        $hit = $rows['norm'][$n] ?? null;

        return is_array($hit) ? $hit : null;
    }
}
