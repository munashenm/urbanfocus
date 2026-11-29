<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Services\AstrumApi;
use App\Services\Suppliers\MultiSupplierResolver;
use App\Services\Suppliers\SupplierSources;
use App\Services\Suppliers\SupplierTagger;
use App\Support\ManualPriceLock;
use App\Support\MultiSupplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MultiSupplierTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        ManualPriceLock::flush();
        $this->dir = sys_get_temp_dir().'/uf-ms-'.uniqid();
        foreach (['syntech', 'esquire', 'pinnacle', 'astrum', 'miro', 'scoop', 'reports', 'backups'] as $d) {
            @mkdir("$this->dir/$d", 0775, true);
        }
        $src = config('suppliers.sources');
        foreach ($src as $key => &$cfg) {
            $cfg['sku_file'] = "$this->dir/$key/skus.txt";
            if (! empty($cfg['feed'])) {
                $cfg['feed']['path'] = "$this->dir/$key/feed.xml";
            }
            if (! empty($cfg['pricelist'])) {
                $cfg['pricelist'] = "$this->dir/$key/pricelist.csv";
            }
        }
        unset($cfg);
        $src['esquire']['reprices'] = false; // default: Esquire price basis unconfirmed
        config([
            'suppliers.sources' => $src,
            'suppliers.tagging.report_dir' => "$this->dir/reports",
            'suppliers.tagging.backup_dir' => "$this->dir/backups",
            'suppliers.multi.report_dir' => "$this->dir/reports",
            'suppliers.multi.backup_dir' => "$this->dir/backups",
            'suppliers.multi.enabled' => false,
            'suppliers.multi.raise_only' => true,
            'suppliers.multi.preference' => ['syntech', 'esquire', 'astrum', 'pinnacle', 'miro', 'scoop'],
            'black_friday.ends_at' => '2020-01-01 00:00:00', // sale over unless a test says otherwise
        ]);
    }

    private function syntechFeed(array $items): void
    {
        $xml = '<?xml version="1.0"?><root><products>';
        foreach ($items as [$sku, $cost, $qty, $ean]) {
            $xml .= "<product><sku>$sku</sku><price>$cost</price><rrp_incl>0</rrp_incl><cptstock>$qty</cptstock><jhbstock>0</jhbstock><dbnstock>0</dbnstock><ean>$ean</ean><categorytree>Networking</categorytree></product>";
        }
        file_put_contents("$this->dir/syntech/feed.xml", $xml.'</products></root>');
    }

    private function esquireFeed(array $items): void
    {
        $xml = '<?xml version="1.0"?><Products>';
        foreach ($items as [$code, $price, $qty]) {
            $xml .= "<Product><ProductCode>$code</ProductCode><Price>$price</Price><AvailableQty>$qty</AvailableQty></Product>";
        }
        file_put_contents("$this->dir/esquire/feed.xml", $xml.'</Products>');
    }

    private function pinnacleFeed(array $items): void
    {
        $xml = '<?xml version="1.0"?><Stock>';
        foreach ($items as [$code, $cost, $qty]) {
            $xml .= "<Item><StockCode>$code</StockCode><ProdPriceExclVAT>$cost</ProdPriceExclVAT><ProdQty>$qty</ProdQty><LastUpdated>".date('Y-m-d H:i:s')."</LastUpdated></Item>";
        }
        file_put_contents("$this->dir/pinnacle/feed.xml", $xml.'</Stock>');
    }

    private function plan(array $products, array $opt = []): array
    {
        $sources = app(SupplierSources::class);

        return app(SupplierTagger::class)->plan(collect($products), $sources->loadAll(), $sources->configs(), $opt);
    }

    private function p(int $id, string $sku, ?string $tag = null, array $extra = []): object
    {
        return (object) array_merge(['id' => $id, 'sku' => $sku, 'supplier_sku' => null, 'barcode' => null,
            'supplier_name' => $tag, 'import_source' => null], $extra);
    }

    // ---------- tagging ----------

    public function test_single_skus_txt_match_is_tagged_and_existing_tags_are_never_overwritten(): void
    {
        file_put_contents("$this->dir/esquire/skus.txt", "# comment\nESQ-1\nTAGGED-1\n");
        $plan = $this->plan([$this->p(1, 'ESQ-1'), $this->p(2, 'TAGGED-1', 'MiRO'), $this->p(3, 'NOPE-1')]);

        $this->assertSame('Esquire', $plan['tags'][1]['supplier_name']);
        $this->assertArrayNotHasKey(2, $plan['tags']);
        $this->assertArrayNotHasKey(3, $plan['tags']);
        $rows = collect($plan['rows'])->keyBy('product_id');
        $this->assertSame('tag_single', $rows[1]['status']);
        $this->assertSame('tag_mismatch', $rows[2]['status']);
        $this->assertSame('unmatched', $rows[3]['status']);
    }

    public function test_multi_match_is_not_picked_arbitrarily(): void
    {
        $this->syntechFeed([['AB-100', 100, 5, ''], ['CD-200', 200, 5, '']]);
        $this->esquireFeed([['AB-100', 90, 3], ['CD-200', 190, 2]]);
        file_put_contents("$this->dir/esquire/skus.txt", "CD-200\n");

        $plan = $this->plan([$this->p(1, 'AB-100'), $this->p(2, 'CD-200')]);
        $rows = collect($plan['rows'])->keyBy('product_id');

        // Neither supplier manages AB-100 today: left blank, both offers recorded.
        $this->assertArrayNotHasKey(1, $plan['tags']);
        $this->assertSame('multi_untagged', $rows[1]['status']);
        $this->assertSame(['esquire', 'syntech'], collect($plan['offers'])->where('product_id', 1)->pluck('supplier')->sort()->values()->all());
        // CD-200 is already synced by Esquire via skus.txt: the current owner is tagged.
        $this->assertSame('Esquire', $plan['tags'][2]['supplier_name']);
        $this->assertSame('tag_sync_owner', $rows[2]['status']);

        $strict = $this->plan([$this->p(2, 'CD-200')], ['owner_wins' => false]);
        $this->assertSame([], $strict['tags']);
    }

    public function test_feed_only_match_for_a_tag_selected_sync_needs_the_flag(): void
    {
        $this->syntechFeed([['SY-1', 100, 5, '']]);
        $this->pinnacleFeed([['PN-1', 50, 2]]);

        $plan = $this->plan([$this->p(1, 'SY-1'), $this->p(2, 'PN-1')]);
        $rows = collect($plan['rows'])->keyBy('product_id');
        $this->assertSame('feed_only_needs_flag', $rows[1]['status']);
        $this->assertArrayNotHasKey(1, $plan['tags']);
        // Pinnacle's sync uses skus.txt only, so tagging does not change what it syncs.
        $this->assertSame(['supplier_name' => 'Pinnacle', 'import_source' => 'pinnacle'], $plan['tags'][2]);

        $flagged = $this->plan([$this->p(1, 'SY-1')], ['include_feed_only' => true]);
        $this->assertSame('Syntech', $flagged['tags'][1]['supplier_name']);
        $this->assertSame('syntech', $flagged['rows'][0]['brings_into_sync']);
    }

    public function test_loose_match_hitting_two_products_is_flagged_not_tagged(): void
    {
        $this->pinnacleFeed([['XY-500', 50, 2]]);
        $plan = $this->plan([$this->p(1, 'XY500'), $this->p(2, 'XY 500')]);

        $this->assertSame([], $plan['tags']);
        $this->assertSame(2, $plan['stats']['dup_candidates']);
        $this->assertStringContainsString('also matches', $plan['rows'][0]['dup_candidate']);
    }

    public function test_tag_command_dry_run_apply_and_rollback(): void
    {
        file_put_contents("$this->dir/astrum/skus.txt", "AS-1\n");
        $this->pinnacleFeed([['PN-1', 50, 2]]);
        $a = Product::factory()->create(['sku' => 'AS-1', 'supplier_name' => null, 'import_source' => null]);
        $b = Product::factory()->create(['sku' => 'PN-1', 'supplier_name' => null]);
        $c = Product::factory()->create(['sku' => 'MI-1', 'supplier_name' => 'MiRO']);

        $this->artisan('suppliers:tag', ['--stamp' => 't1'])->assertExitCode(0);
        $this->assertFileExists("$this->dir/reports/suppliertag-t1.csv");
        $this->assertFileExists("$this->dir/reports/suppliertag-t1-summary.txt");
        $this->assertNull($a->fresh()->supplier_name);
        $this->assertSame(0, DB::table('product_supplier_offers')->count());

        $this->artisan('suppliers:tag', ['--apply' => true, '--stamp' => 't2'])->assertExitCode(0);
        $this->assertSame('Astrum', $a->fresh()->supplier_name);
        $this->assertSame('astrum', $a->fresh()->import_source);
        $this->assertSame('Pinnacle', $b->fresh()->supplier_name);
        $this->assertSame('MiRO', $c->fresh()->supplier_name);
        $this->assertSame(1, DB::table('product_supplier_offers')->where('product_id', $c->id)->where('supplier', 'miro')->count());
        $this->assertFileExists("$this->dir/backups/suppliertag-before-t2.jsonl");
        $this->assertFileExists("$this->dir/backups/suppliertag-rollback-t2.csv");
        $this->assertSame(1, Product::where('sku', 'AS-1')->count()); // no duplicates

        $this->artisan('suppliers:tag', ['--rollback' => "$this->dir/backups/suppliertag-rollback-t2.csv"])->assertExitCode(0);
        $this->assertNull($a->fresh()->supplier_name);
        $this->assertNull($a->fresh()->import_source);
        $this->assertNull($b->fresh()->supplier_name);
        $this->assertSame('MiRO', $c->fresh()->supplier_name);
        $this->assertSame(0, DB::table('product_supplier_offers')->count());
    }

    public function test_offers_refresh_reads_cached_feeds(): void
    {
        $this->syntechFeed([['AB-100', 100, 5, '']]);
        $this->esquireFeed([['XYZ', 80, 1]]); // AB-100 missing from Esquire's in-stock feed
        $p = Product::factory()->create(['sku' => 'AB-100']);
        foreach (['syntech', 'esquire'] as $s) {
            DB::table('product_supplier_offers')->insert(['product_id' => $p->id, 'supplier' => $s, 'supplier_sku' => 'AB-100',
                'created_at' => now(), 'updated_at' => now()]);
        }

        $this->artisan('suppliers:offers-refresh')->assertExitCode(0);

        $syn = DB::table('product_supplier_offers')->where('supplier', 'syntech')->first();
        $this->assertSame(100.0, (float) $syn->cost_excl);
        $this->assertSame(5, (int) $syn->stock_qty);
        $this->assertNotNull($syn->feed_updated_at);
        $esq = DB::table('product_supplier_offers')->where('supplier', 'esquire')->first();
        $this->assertSame(0, (int) $esq->stock_qty);
        $this->assertNull($esq->cost_excl);
        $this->assertSame(1999.0, (float) $p->fresh()->price); // products untouched
    }

    // ---------- resolver ----------

    private function resolve(array $product, array $offers, bool $bf = false): array
    {
        $p = (object) array_merge(['price' => 1000, 'sale_price' => null, 'cost_price' => 500, 'stock_quantity' => 3,
            'in_stock' => true, 'price_locked_at' => null], $product);
        $configs = config('suppliers.sources');
        $configs['esquire']['reprices'] = true;

        return app(MultiSupplierResolver::class)->resolve($p, $offers, Carbon::now(), $bf, $configs, config('suppliers.multi'));
    }

    private function o(string $s, ?float $cost, ?int $qty, int $hoursAgo = 1): array
    {
        return ['supplier' => $s, 'cost_excl' => $cost, 'stock_qty' => $qty, 'feed_updated_at' => Carbon::now()->subHours($hoursAgo)];
    }

    public function test_cheapest_fresh_in_stock_supplier_sets_cost_and_tier_price(): void
    {
        config(['suppliers.multi.raise_only' => false]); // pure rule; raise-only covered below
        $r = $this->resolve([], [
            $this->o('syntech', 520, 4),
            $this->o('esquire', 480, 2),
            $this->o('astrum', 400, 0),        // cheapest but out of stock
            $this->o('pinnacle', 300, 9, 30),  // cheapest but stale (30h)
        ]);
        $this->assertSame('esquire', $r['preferred_supplier']);
        $this->assertSame(480.0, $r['effective_cost']);
        $this->assertSame((float) AstrumApi::tieredPrice(480)['price'], $r['new_price']);
        $this->assertTrue($r['new_in_stock']);
        $this->assertSame(6, $r['new_stock_qty']);
    }

    public function test_tie_goes_to_configured_preference(): void
    {
        $r = $this->resolve([], [$this->o('astrum', 500, 2), $this->o('syntech', 500, 1)]);
        $this->assertSame('syntech', $r['preferred_supplier']);
        config(['suppliers.multi.preference' => ['astrum', 'syntech']]);
        $r = $this->resolve([], [$this->o('astrum', 500, 2), $this->o('syntech', 500, 1)]);
        $this->assertSame('astrum', $r['preferred_supplier']);
    }

    public function test_locked_price_is_never_lowered_but_may_rise(): void
    {
        $r = $this->resolve(['price' => 1000, 'price_locked_at' => now()], [$this->o('syntech', 600, 2), $this->o('astrum', 650, 1)]);
        $this->assertLessThan(1000, $r['target_price']);
        $this->assertSame(1000.0, $r['new_price']);
        $this->assertSame('manual_lock_kept', $r['price_note']);

        $r = $this->resolve(['price' => 900, 'price_locked_at' => now()], [$this->o('syntech', 760, 2), $this->o('astrum', 800, 1)]);
        $this->assertGreaterThan(900, $r['new_price']);
    }

    public function test_black_friday_and_sale_items_are_untouched(): void
    {
        $r = $this->resolve(['in_stock' => false, 'stock_quantity' => 0], [$this->o('syntech', 100, 5), $this->o('astrum', 90, 5)], true);
        $this->assertSame('black_friday', $r['skip']);

        $r = $this->resolve(['sale_price' => 900], [$this->o('syntech', 100, 5), $this->o('astrum', 90, 5)]);
        $this->assertSame('on_sale', $r['price_note']);
        $this->assertSame(1000.0, $r['new_price']);
    }

    public function test_stock_only_supplier_being_cheapest_is_flagged_not_priced(): void
    {
        $r = $this->resolve([], [$this->o('pinnacle', 300, 5), $this->o('syntech', 500, 5)]);
        $this->assertSame('pinnacle', $r['preferred_supplier']);
        $this->assertStringStartsWith('conflict_cheapest_is_stock_only', $r['price_note']);
        $this->assertSame(1000.0, $r['new_price']);
    }

    public function test_stock_rules(): void
    {
        $r = $this->resolve([], [$this->o('syntech', 500, 0), $this->o('astrum', 500, 0)]);
        $this->assertFalse($r['new_in_stock']);
        $this->assertSame(0, $r['new_stock_qty']);

        $r = $this->resolve(['in_stock' => true, 'stock_quantity' => 3], [$this->o('syntech', 500, 5, 48), $this->o('astrum', 500, 5, 48)]);
        $this->assertSame('no_fresh_offers', $r['stock_note']);
        $this->assertTrue($r['new_in_stock']);
        $this->assertSame(3, $r['new_stock_qty']);
    }

    public function test_resolve_dry_run_reports_and_apply_needs_the_flag(): void
    {
        $p = Product::factory()->create(['sku' => 'MS-1', 'price' => 700, 'cost_price' => 500, 'stock_quantity' => 0, 'in_stock' => false]);
        foreach ([['syntech', 600, 3], ['astrum', 650, 1]] as [$s, $c, $q]) {
            DB::table('product_supplier_offers')->insert(['product_id' => $p->id, 'supplier' => $s, 'cost_excl' => $c, 'stock_qty' => $q,
                'feed_updated_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->artisan('suppliers:resolve', ['--stamp' => 'r1'])->assertExitCode(0);
        $this->assertFileExists("$this->dir/reports/multisupplier-r1.csv");
        $this->assertFalse((bool) $p->fresh()->in_stock);

        $this->artisan('suppliers:resolve', ['--apply' => true])->assertExitCode(1);
        $this->assertFalse((bool) $p->fresh()->in_stock);

        config(['suppliers.multi.enabled' => true]);
        $this->artisan('suppliers:resolve', ['--apply' => true, '--stamp' => 'r2'])->assertExitCode(0);
        $fresh = $p->fresh();
        $this->assertTrue((bool) $fresh->in_stock);
        $this->assertSame(4, (int) $fresh->stock_quantity);
        $this->assertSame(600.0, (float) $fresh->cost_price);
        $this->assertSame((float) AstrumApi::tieredPrice(600)['price'], (float) $fresh->price);

        $this->artisan('suppliers:resolve', ['--rollback' => "$this->dir/backups/multisupplier-before-r2.jsonl"])->assertExitCode(0);
        $this->assertFalse((bool) $p->fresh()->in_stock);
        $this->assertSame(700.0, (float) $p->fresh()->price);
    }

    public function test_raise_only_never_cuts_a_current_price_but_still_raises(): void
    {
        // Default (decision 4): the cheaper tier price is NOT applied to an unlocked product
        // (covers Syntech's higher v3 sync price too).
        $r = $this->resolve(['price' => 1000], [$this->o('syntech', 480, 2), $this->o('astrum', 500, 1)]);
        $this->assertLessThan(1000, $r['target_price']);
        $this->assertSame(1000.0, $r['new_price']);
        $this->assertSame('raise_only_kept', $r['price_note']);

        // Raises still happen.
        $r = $this->resolve(['price' => 600], [$this->o('syntech', 480, 2), $this->o('astrum', 500, 1)]);
        $this->assertSame((float) AstrumApi::tieredPrice(480)['price'], $r['new_price']);
        $this->assertGreaterThan(600, $r['new_price']);

        // End to end through suppliers:resolve --apply with the flag on.
        $p = Product::factory()->create(['sku' => 'RO-1', 'price' => 1000, 'cost_price' => 500]);
        foreach ([['syntech', 480, 3], ['astrum', 500, 1]] as [$s, $c, $q]) {
            DB::table('product_supplier_offers')->insert(['product_id' => $p->id, 'supplier' => $s, 'cost_excl' => $c, 'stock_qty' => $q,
                'feed_updated_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now()]);
        }
        config(['suppliers.multi.enabled' => true]);
        $this->artisan('suppliers:resolve', ['--apply' => true, '--stamp' => 'ro'])->assertExitCode(0);
        $this->assertSame(1000.0, (float) $p->fresh()->price);
    }

    public function test_syncs_only_skip_multi_supplier_products_when_enabled(): void
    {
        $multi = Product::factory()->create(['sku' => 'M-1']);
        $single = Product::factory()->create(['sku' => 'S-1']);
        foreach (['syntech', 'esquire'] as $s) {
            DB::table('product_supplier_offers')->insert(['product_id' => $multi->id, 'supplier' => $s, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('product_supplier_offers')->insert(['product_id' => $single->id, 'supplier' => 'syntech', 'created_at' => now(), 'updated_at' => now()]);
        $map = ['M-1' => $multi->id, 'S-1' => $single->id];

        $this->assertSame($map, MultiSupplier::withoutOwned($map));
        $this->assertSame(['M-1' => null, 'S-1' => null], MultiSupplier::withoutOwnedSkus(['M-1' => null, 'S-1' => null]));

        config(['suppliers.multi.enabled' => true]);
        $this->assertSame(['S-1' => $single->id], MultiSupplier::withoutOwned($map));
        $this->assertSame(['S-1' => null], MultiSupplier::withoutOwnedSkus(['M-1' => null, 'S-1' => null]));
    }
}
