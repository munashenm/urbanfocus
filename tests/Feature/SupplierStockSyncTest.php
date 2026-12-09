<?php

namespace Tests\Feature;

use App\Console\Commands\SyncPinnacleStock;
use App\Models\Category;
use App\Models\Product;
use App\Services\SearchService;
use App\Services\Suppliers\StockReconciler;
use App\Services\Suppliers\SupplierSources;
use App\Support\FeedFreshness;
use App\Support\StockSyncParity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SupplierStockSyncTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/uf-stocksync-'.uniqid();
        @mkdir($this->dir, 0775, true);
        config(['black_friday.ends_at' => '2020-01-01 00:00:00', 'suppliers.multi.enabled' => false]);
        StockSyncParity::flush();
    }

    private function product(string $sku, array $attrs = []): Product
    {
        $cat = Category::query()->first() ?? Category::create(['name' => 'Laptops', 'slug' => 'laptops', 'is_active' => true]);

        return Product::create(array_merge([
            'category_id' => $cat->id,
            'name' => 'Item '.$sku,
            'slug' => 'item-'.strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $sku)),
            'sku' => $sku,
            'price' => 1000,
            'cost_price' => 0,
            'stock_quantity' => 0,
            'manage_stock' => false,
            'in_stock' => true,
            'is_active' => true,
        ], $attrs));
    }

    /** A loaded source in SupplierSources::loadAll() shape. */
    private function source(string $key, array $stock, array $listed = [], ?int $updatedAt = null): array
    {
        $rows = ['exact' => [], 'norm' => [], 'ean' => []];
        foreach ($stock as $code => $qty) {
            SupplierSources::addRow($rows, ['code' => (string) $code, 'stock' => $qty, 'ean' => '']);
        }

        return ['key' => $key, 'listed' => $listed, 'rows' => $rows, 'updated_at' => $updatedAt ?? time(), 'notes' => []];
    }

    // ---- StockSyncParity -------------------------------------------------------------------

    public function test_parity_records_last_in_stock_and_republishes_only_stale_hidden_rows(): void
    {
        $hidden = $this->product('HID-1', ['in_stock' => false, 'is_active' => false, 'oos_hidden_at' => now()->subDays(3)]);
        $draft = $this->product('DRAFT-1', ['in_stock' => false, 'is_active' => false]);
        $going = $this->product('GO-1', ['in_stock' => true]);

        StockSyncParity::write($hidden->id, ['in_stock' => true, 'stock_quantity' => 4], false);
        StockSyncParity::write($draft->id, ['in_stock' => true, 'stock_quantity' => 4], false);
        StockSyncParity::write($going->id, ['in_stock' => false, 'stock_quantity' => 0], true);

        $h = $hidden->fresh();
        $this->assertTrue((bool) $h->is_active);
        $this->assertNull($h->oos_hidden_at);
        $this->assertNotNull($h->last_in_stock_at);
        $this->assertFalse((bool) $draft->fresh()->is_active, 'draft hidden for another reason stays hidden');
        $this->assertNotNull($going->fresh()->last_in_stock_at, 'time it went out of stock is recorded');

        $none = StockSyncParity::augment(['price' => 5], true);
        $this->assertArrayNotHasKey('last_in_stock_at', $none);
        $stillOut = StockSyncParity::augment(['in_stock' => false, 'stock_quantity' => 0], false);
        $this->assertArrayNotHasKey('last_in_stock_at', $stillOut);
    }

    // ---- FeedFreshness ---------------------------------------------------------------------

    public function test_feed_freshness_reads_feed_timestamp_and_only_stops_when_enabled(): void
    {
        $old = $this->dir.'/old.xml';
        file_put_contents($old, '<?xml version="1.0"?><Root><ExportCreated>'.date('Y-m-d H:i:s', time() - 72 * 3600).'</ExportCreated><Item/></Root>');
        $none = $this->dir.'/none.xml';
        file_put_contents($none, '<Root><Item/></Root>');

        $i = FeedFreshness::inspect($old);
        $this->assertSame('ExportCreated', $i['tag']);
        $this->assertEqualsWithDelta(72, $i['age_hours'], 0.2);
        $this->assertNull(FeedFreshness::stopReason($i, 0), '0 = report only');
        $this->assertNotNull(FeedFreshness::stopReason($i, 24));
        $this->assertNull(FeedFreshness::stopReason($i, 96));
        $n = FeedFreshness::inspect($none);
        $this->assertNull($n['age_hours']);
        $this->assertNull(FeedFreshness::stopReason($n, 24), 'no timestamp never stops');
        $this->assertNull(FeedFreshness::inspect($this->dir.'/missing.xml')['at']);
    }

    // ---- StockReconciler -------------------------------------------------------------------

    private function reconciler(): StockReconciler
    {
        return app(StockReconciler::class);
    }

    public function test_reconciler_classifies_and_flips_only_proven_no_stock(): void
    {
        config(['suppliers.sources' => [
            'syntech' => ['name' => 'Syntech'],
            'pinnacle' => ['name' => 'Pinnacle'],
        ]]);
        $zero = $this->product('ZERO-1', ['supplier_name' => 'Syntech']);
        $backed = $this->product('BACK-1', ['supplier_name' => 'Syntech']);
        $mixed = $this->product('MIX-1', ['supplier_name' => 'Syntech']);           // zero here, unknown at pinnacle
        $miro = $this->product('MIRO-1', ['supplier_name' => 'MiRO']);              // no data on this server
        $nothing = $this->product('NONE-1');                                        // no evidence at all
        $restock = $this->product('RE-1', ['in_stock' => false, 'supplier_name' => 'Pinnacle']);
        $quote = $this->product('QUOTE-1', ['supplier_name' => 'Syntech', 'specifications' => ['Quote only' => true]]);

        $loaded = [
            'syntech' => $this->source('syntech', ['ZERO-1' => 0, 'BACK-1' => 5, 'MIX-1' => 0, 'QUOTE-1' => 0]),
            'pinnacle' => $this->source('pinnacle', ['MIX-1' => null, 'RE-1' => 9]),
        ];
        $plan = $this->reconciler()->plan($loaded);
        $by = collect($plan['rows'])->keyBy('sku');

        $this->assertSame('to_oos', $by['ZERO-1']['action']);
        $this->assertArrayNotHasKey('BACK-1', $by->all(), 'backed and in stock: nothing to report');
        $this->assertSame('unverified', $by['MIX-1']['class']);
        $this->assertSame('unverified', $by['MIRO-1']['class']);
        $this->assertSame('unverified', $by['NONE-1']['class']);
        $this->assertSame('restock_candidate', $by['RE-1']['action']);
        $this->assertSame('skip:quote_only', $by['QUOTE-1']['action']);
        $this->assertSame(1, $plan['stats']['to_oos']);

        // Dry run = plan only: nothing written.
        $this->assertTrue((bool) $zero->fresh()->in_stock);

        $r = $this->reconciler()->apply($plan, false, $this->dir, 't1');
        $this->assertSame(1, $r['applied']);
        $this->assertSame(0, $r['restocked'], 'restock needs --restock');
        $this->assertFileExists($r['backup']);
        $z = $zero->fresh();
        $this->assertFalse((bool) $z->in_stock);
        $this->assertSame(0, (int) $z->stock_quantity);
        $this->assertTrue((bool) $z->is_active, 'never unpublished');
        $this->assertSame(1000.0, (float) $z->price, 'price untouched');
        foreach ([$backed, $mixed, $miro, $nothing, $quote] as $p) {
            $this->assertTrue((bool) $p->fresh()->in_stock, $p->sku.' untouched');
        }
        $this->assertFalse((bool) $restock->fresh()->in_stock);

        $r2 = $this->reconciler()->apply($this->reconciler()->plan($loaded), true, $this->dir, 't2');
        $this->assertSame(1, $r2['restocked']);
        $re = $restock->fresh();
        $this->assertTrue((bool) $re->in_stock);
        $this->assertSame(9, (int) $re->stock_quantity);
        $this->assertSame(2, Product::count() - Product::where('in_stock', true)->count() + 1, 'only ZERO-1 is out of stock');
    }

    public function test_stale_source_is_never_proof_of_no_stock(): void
    {
        config(['suppliers.sources' => ['syntech' => ['name' => 'Syntech']], 'suppliers.multi.fresh_hours' => 24]);
        $p = $this->product('OLD-1', ['supplier_name' => 'Syntech']);
        $plan = $this->reconciler()->plan(['syntech' => $this->source('syntech', ['OLD-1' => 0], [], time() - 72 * 3600)]);
        $this->assertSame('unverified', $plan['rows'][0]['class']);
        $this->assertSame(0, $plan['stats']['to_oos']);
    }

    public function test_reconciler_cap_aborts_without_writing(): void
    {
        config(['suppliers.sources' => ['syntech' => ['name' => 'Syntech']]]);
        $stock = [];
        for ($i = 1; $i <= 30; $i++) {
            $this->product('CAP-'.$i, ['supplier_name' => 'Syntech']);
            $stock['CAP-'.$i] = 0;
        }
        $plan = $this->reconciler()->plan(['syntech' => $this->source('syntech', $stock)]);
        $this->assertSame(30, $plan['stats']['to_oos']);
        $r = $this->reconciler()->apply($plan, false, $this->dir, 'cap');
        $this->assertNotNull($r['aborted']);
        $this->assertSame(30, Product::where('in_stock', true)->count());
        $this->assertSame([], glob($this->dir.'/*.jsonl'));

        $r = $this->reconciler()->apply($plan, false, $this->dir, 'rows', 1.0, 10);
        $this->assertNotNull($r['aborted'], 'row cap');
    }

    public function test_rollback_restores_only_rows_unchanged_since(): void
    {
        config(['suppliers.sources' => ['syntech' => ['name' => 'Syntech']]]);
        $a = $this->product('RB-A', ['supplier_name' => 'Syntech', 'manage_stock' => true, 'stock_quantity' => 3]);
        $b = $this->product('RB-B', ['supplier_name' => 'Syntech']);
        $plan = $this->reconciler()->plan(['syntech' => $this->source('syntech', ['RB-A' => 0, 'RB-B' => 0])]);
        $r = $this->reconciler()->apply($plan, false, $this->dir, 'rb');
        $this->assertSame(2, $r['applied']);

        DB::table('products')->where('id', $b->id)->update(['in_stock' => true, 'stock_quantity' => 2]); // a later sync restocked it

        $dry = $this->reconciler()->rollback($r['backup'], false);
        $this->assertSame(['restored' => 1, 'skipped' => 1], $dry);
        $this->assertFalse((bool) $a->fresh()->in_stock, 'dry rollback writes nothing');

        $live = $this->reconciler()->rollback($r['backup'], true);
        $this->assertSame(1, $live['restored']);
        $fa = $a->fresh();
        $this->assertSame(3, (int) $fa->stock_quantity);
        $this->assertTrue((bool) $fa->in_stock);
        $this->assertSame(2, (int) $b->fresh()->stock_quantity, 'changed row left alone');
    }

    public function test_stock_reconcile_command_defaults_to_dry_run(): void
    {
        config(['suppliers.sources' => []]);
        $p = $this->product('CMD-1');
        $this->artisan('stock:reconcile', ['--stamp' => 'cmdtest'])->assertExitCode(0);
        $this->assertTrue((bool) $p->fresh()->in_stock);
        $this->assertFileExists(storage_path('app/reports/stock-reconcile-cmdtest.csv'));
        @unlink(storage_path('app/reports/stock-reconcile-cmdtest.csv'));
    }

    // ---- Pinnacle tag selection + below-cost report ----------------------------------------

    public function test_pinnacle_tag_selection_adds_tagged_products_but_not_other_suppliers_lists(): void
    {
        $other = $this->dir.'/syntech_skus.txt';
        file_put_contents($other, "DUAL-1\n");
        $this->product('PIN-1', ['supplier_name' => 'Pinnacle', 'supplier_sku' => 'PC-0001']);
        $this->product('PIN-2', ['supplier_name' => null, 'import_source' => 'pinnacle']);
        $this->product('DUAL-1', ['supplier_name' => 'Pinnacle']);
        $this->product('SYN-1', ['supplier_name' => 'Syntech', 'import_source' => 'pinnacle']);
        $this->product('LISTED-1', ['supplier_name' => 'Pinnacle']);

        $cmd = app(SyncPinnacleStock::class);
        [$listed, $added] = $cmd->withTaggedProducts(['LISTED-1' => 'X1'], ['supplier_name' => 'Pinnacle', 'other_sku_files' => [$other]]);

        $this->assertSame(2, $added);
        $this->assertSame('PC-0001', $listed['PIN-1']);
        $this->assertArrayHasKey('PIN-2', $listed);
        $this->assertSame('X1', $listed['LISTED-1']);
        $this->assertArrayNotHasKey('DUAL-1', $listed);
        $this->assertArrayNotHasKey('SYN-1', $listed);
    }

    public function test_pinnacle_below_cost_report_flags_without_changing_prices(): void
    {
        $p = $this->product('LOSS-1', ['price' => 100]);
        $cmd = app(SyncPinnacleStock::class);
        $m = new \ReflectionMethod($cmd, 'writeBelowCostReport');
        $m->setAccessible(true);
        $path = $this->dir.'/below.csv';
        $n = $m->invoke($cmd, $path, [
            ['LOSS-1', 'PC1', 500.0, 100.0, null, null, 3],
            ['OK-1', 'PC2', 10.0, 5000.0, null, null, 1],
            ['NOCOST', 'PC3', 0.0, 1.0, null, null, 1],
        ]);
        $this->assertSame(1, $n);
        $csv = array_map('str_getcsv', file($path, FILE_IGNORE_NEW_LINES));
        $this->assertCount(2, $csv);
        $this->assertSame('LOSS-1', $csv[1][0]);
        $this->assertSame(100.0, (float) $p->fresh()->price);
    }

    // ---- Syntech missing-from-feed ---------------------------------------------------------

    private function syntechFeed(array $stock): void
    {
        $x = '<?xml version="1.0"?><feed><products>';
        foreach ($stock as $sku => $q) {
            $x .= "<product><sku>{$sku}</sku><cptstock>{$q}</cptstock><jhbstock>0</jhbstock><dbnstock>0</dbnstock><price>0</price><categorytree>IT</categorytree></product>";
        }
        $x .= '</products><!-- '.str_repeat('x', 110000).' --></feed>';
        file_put_contents($this->dir.'/feed.xml', $x);
    }

    private function syntechConfig(): void
    {
        config(['syntech.storage_dir' => $this->dir, 'syntech.sku_file' => $this->dir.'/none.txt', 'syntech.chunk_pause_ms' => 0,
            'syntech.feed_max_age_minutes' => 600, 'syntech.missing_oos' => true, 'syntech.max_feed_age_hours' => 0]);
    }

    public function test_syntech_missing_sku_goes_out_of_stock_by_default_and_keep_missing_opts_out(): void
    {
        $this->syntechConfig();
        $in = $this->product('S-IN', ['supplier_name' => 'Syntech']);
        $gone = $this->product('S-GONE', ['supplier_name' => 'Syntech']);
        $this->syntechFeed(['S-IN' => 4]);

        $this->artisan('syntech:sync', ['--keep-missing' => true])->assertExitCode(0);
        $this->assertTrue((bool) $gone->fresh()->in_stock);

        $this->artisan('syntech:sync')->assertExitCode(0);
        $g = $gone->fresh();
        $this->assertFalse((bool) $g->in_stock);
        $this->assertTrue((bool) $g->is_active, 'still listed');
        $this->assertNotNull($g->last_in_stock_at);
        $this->assertSame(4, (int) $in->fresh()->stock_quantity);
    }

    public function test_syntech_missing_oos_is_skipped_when_too_many_are_missing(): void
    {
        $this->syntechConfig();
        $feed = [];
        for ($i = 1; $i <= 25; $i++) {
            $this->product('S-'.$i, ['supplier_name' => 'Syntech']);
            if ($i <= 15) {
                $feed['S-'.$i] = 2;
            }
        }
        $this->syntechFeed($feed); // 10 of 25 (40%) missing > 30% cap
        $this->artisan('syntech:sync')->assertExitCode(0);
        $this->assertSame(25, Product::where('in_stock', true)->count());
    }

    public function test_syntech_stale_feed_stops_when_max_age_set(): void
    {
        $this->syntechConfig();
        config(['syntech.max_feed_age_hours' => 24]);
        $p = $this->product('S-OLD', ['supplier_name' => 'Syntech']);
        $x = '<?xml version="1.0"?><feed><generated>'.date('Y-m-d H:i:s', time() - 48 * 3600).'</generated><products></products><!-- '.str_repeat('x', 110000).' --></feed>';
        file_put_contents($this->dir.'/feed.xml', $x);
        $this->artisan('syntech:sync')->assertExitCode(1);
        $this->assertTrue((bool) $p->fresh()->in_stock);
    }

    // ---- Out-of-stock visibility flag ------------------------------------------------------

    public function test_oos_always_visible_flag_lists_out_of_stock_items_in_search_and_storefront_scope(): void
    {
        config(['catalog.hide_out_of_stock' => true, 'catalog.list_eligible_out_of_stock' => false]);
        $this->product('VIS-IN', ['name' => 'Widget router in']);
        $this->product('VIS-OUT', ['name' => 'Widget router out', 'in_stock' => false]);

        config(['catalog.oos_always_visible' => false]);
        $this->assertSame(['VIS-IN'], app(SearchService::class)->productQuery('Widget router')->pluck('sku')->all());
        $this->assertSame(['VIS-IN'], Product::query()->availableOrListableOos()->pluck('sku')->all());

        config(['catalog.oos_always_visible' => true]);
        $this->assertSame(['VIS-IN', 'VIS-OUT'], app(SearchService::class)->productQuery('Widget router')->pluck('sku')->all(), 'in stock first');
        $this->assertEqualsCanonicalizing(['VIS-IN', 'VIS-OUT'], Product::query()->availableOrListableOos()->pluck('sku')->all());
    }
}
