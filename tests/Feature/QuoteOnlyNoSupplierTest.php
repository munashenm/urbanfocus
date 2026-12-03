<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Services\CatalogOosPolicy;
use App\Services\FeedService;
use App\Services\HighMarginCatalogService;
use App\Services\QuoteOnlyBackfill;
use App\Services\TargetRangeCatalogService;
use App\Support\CatalogStockGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Catalogue rows that no supplier backs are request-a-quote, never "In Stock"
 * (ops/quoteonly1203 data step + the catalogue sync / create guard).
 */
class QuoteOnlyNoSupplierTest extends TestCase
{
    use RefreshDatabase;

    private string $backupDir;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'social-posting.enabled' => false,
            'catalog.target_range_path' => base_path('tests/fixtures/target-range-sample.json'),
            'catalog.high_margin_path' => base_path('tests/fixtures/high-margin-sample.php'),
        ]);
        CatalogStockGuard::flush();
        Cache::flush();

        $this->backupDir = storage_path('framework/testing/quoteonly-'.uniqid());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->backupDir);
        parent::tearDown();
    }

    /** A catalogue-created listing, as the target-range sync used to leave it. */
    private function catalogueProduct(string $sku, array $overrides = []): Product
    {
        $category = Category::query()->first() ?? Category::create(['name' => 'Laptops', 'slug' => 'laptops', 'is_active' => true]);

        return Product::factory()->create(array_merge([
            'category_id' => $category->id,
            'sku' => $sku,
            'name' => 'Catalogue Laptop '.$sku,
            'slug' => 'catalogue-laptop-'.strtolower($sku),
            'price' => 25999,
            'sale_price' => null,
            'cost_price' => 21000,
            'stock_quantity' => 0,
            'manage_stock' => false,
            'in_stock' => true,
            'is_active' => true,
            'specifications' => ['Urban Focus range' => 'Target range', 'Processor' => 'Core Ultra 7'],
        ], $overrides));
    }

    public function test_backfill_switches_only_unbacked_listings_and_leaves_prices_alone(): void
    {
        $a = $this->catalogueProduct('QT-A');
        $b = $this->catalogueProduct('QT-B', ['supplier_name' => 'SomeDealer']);
        $c = $this->catalogueProduct('QT-C', ['manage_stock' => true, 'stock_quantity' => 4]);
        $d = $this->catalogueProduct('QT-D');
        DB::table('product_supplier_offers')->insert([
            'product_id' => $d->id, 'supplier' => 'syntech', 'cost_excl' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $e = $this->catalogueProduct('QT-E', ['in_stock' => false]);
        $f = $this->catalogueProduct('QT-F');
        $listed = ['QT-A', 'QT-B', 'QT-C', 'QT-D', 'QT-E', 'QT-MISSING'];

        $dry = (new QuoteOnlyBackfill)->apply(false, $this->backupDir, $listed);
        $this->assertSame(1, $dry['applied']);
        $this->assertNull($dry['backup']);
        $this->assertTrue($a->fresh()->in_stock, 'dry run must not write');

        $result = (new QuoteOnlyBackfill)->apply(true, $this->backupDir, $listed);

        $this->assertSame(1, $result['applied']);
        $this->assertSame(['QT-A'], $result['skus']);
        $this->assertSame(3, $result['skipped']['supplier_backed']);
        $this->assertSame(1, $result['skipped']['already_not_in_stock']);
        $this->assertSame(1, $result['skipped']['not_found']);

        $a = $a->fresh();
        $this->assertFalse($a->in_stock);
        $this->assertTrue($a->isQuoteOnly());
        $this->assertSame('REQUEST A QUOTE', $a->availabilityLabel());
        $this->assertTrue((bool) $a->is_oos_listable);
        $this->assertSame(25999.0, (float) $a->price);
        $this->assertSame('Core Ultra 7', $a->specifications['Processor']);

        foreach ([$b, $c, $d, $f] as $untouched) {
            $fresh = $untouched->fresh();
            $this->assertSame((bool) $untouched->in_stock, (bool) $fresh->in_stock, $untouched->sku);
            $this->assertFalse($fresh->isQuoteOnly(), $untouched->sku);
        }
        $this->assertTrue($b->fresh()->in_stock);
        $this->assertTrue($c->fresh()->isAvailable());
        $this->assertTrue($f->fresh()->in_stock, 'not on the list');
        $this->assertFalse($e->fresh()->isQuoteOnly());
    }

    public function test_backfill_writes_backup_csv_and_rollback_restores_prior_values(): void
    {
        $a = $this->catalogueProduct('QT-A');
        $before = DB::table('products')->where('id', $a->id)->first();

        $result = (new QuoteOnlyBackfill)->apply(true, $this->backupDir, ['QT-A']);

        $this->assertNotNull($result['backup']);
        $this->assertFileExists($result['backup']);
        $rows = array_map('str_getcsv', file($result['backup'], FILE_IGNORE_NEW_LINES));
        $header = array_shift($rows);
        $this->assertCount(1, $rows);
        $row = array_combine($header, $rows[0]);
        $this->assertSame('QT-A', $row['sku']);
        $this->assertSame('1', (string) $row['in_stock']);
        $this->assertSame((string) $before->specifications, $row['specifications']);

        // Price is changed later by something else: rollback must not touch it.
        DB::table('products')->where('id', $a->id)->update(['price' => 27000]);

        $dry = (new QuoteOnlyBackfill)->rollback(false, $result['backup']);
        $this->assertSame(1, $dry['restored']);
        $this->assertTrue($a->fresh()->isQuoteOnly(), 'dry rollback must not write');

        $rolled = (new QuoteOnlyBackfill)->rollback(true, $result['backup']);
        $this->assertSame(1, $rolled['restored']);

        $a = $a->fresh();
        $this->assertTrue($a->in_stock);
        $this->assertFalse($a->isQuoteOnly());
        $this->assertSame($before->specifications, DB::table('products')->where('id', $a->id)->value('specifications'));
        $this->assertSame(27000.0, (float) $a->price);

        // Rolling back twice is a no-op.
        $again = (new QuoteOnlyBackfill)->rollback(true, $result['backup']);
        $this->assertSame(0, $again['restored']);
        $this->assertSame(1, $again['skipped']);
    }

    public function test_rollback_finds_the_newest_backup_without_a_path(): void
    {
        $this->catalogueProduct('QT-A');
        $backfill = new QuoteOnlyBackfill;
        $result = $backfill->apply(true, $this->backupDir, ['QT-A']);

        $this->assertSame($result['backup'], $backfill->latestBackup($this->backupDir));
        $this->assertNull($backfill->latestBackup($this->backupDir.'-none'));
    }

    public function test_backfill_binds_mixed_numeric_and_alphanumeric_skus_as_strings(): void
    {
        $numeric = $this->catalogueProduct('910201', ['slug' => 'qo-num']);
        $alpha = $this->catalogueProduct('DS-2CD2387G2-LU', ['slug' => 'qo-alpha']);

        $bindings = [];
        DB::listen(function ($query) use (&$bindings) {
            if (! str_contains(strtolower($query->sql), 'sku')) {
                return;
            }
            foreach ($query->bindings as $binding) {
                $bindings[] = $binding;
            }
        });

        $result = (new QuoteOnlyBackfill)->plan(['910201', 'DS-2CD2387G2-LU']);

        $this->assertSame('apply', $result['rows'][0]['action']);
        $this->assertSame('apply', $result['rows'][1]['action']);
        $this->assertSame($numeric->id, $result['rows'][0]['product']->id);
        $this->assertSame($alpha->id, $result['rows'][1]['product']->id);

        $wanted = ['910201', 'DS-2CD2387G2-LU'];
        $seen = [];
        foreach ($bindings as $binding) {
            if (is_int($binding) && in_array((string) $binding, $wanted, true)) {
                $this->fail('SKU binding must be a string, got int '.$binding);
            }
            if (is_string($binding) && in_array($binding, $wanted, true)) {
                $seen[$binding] = true;
            }
        }
        foreach ($wanted as $sku) {
            $this->assertArrayHasKey($sku, $seen, "expected string binding for SKU {$sku}");
        }
    }

    public function test_committed_sku_list_is_the_seventy_and_never_carries_costs(): void
    {
        $backfill = new QuoteOnlyBackfill;
        $skus = $backfill->skus();

        $this->assertCount(70, $skus);
        $this->assertContains('DS-2CD2387G2-LU', $skus);
        $this->assertCount(70, array_unique(array_map('strtoupper', $skus)));

        $header = trim((string) strtok((string) file_get_contents(base_path(QuoteOnlyBackfill::SKU_CSV)), "\n"));
        $this->assertSame('sku,name', $header);
    }

    public function test_backfill_with_the_committed_list_changes_all_seventy_and_excludes_newly_backed_ones(): void
    {
        $backfill = new QuoteOnlyBackfill;
        $skus = $backfill->skus();
        foreach ($skus as $i => $sku) {
            $this->catalogueProduct($sku, ['slug' => 'qo-'.$i]);
        }
        // Two of them have since gained a supplier match.
        Product::where('sku', $skus[0])->update(['supplier_cost_price' => 900]);
        Product::where('sku', $skus[1])->update(['manage_stock' => true, 'stock_quantity' => 2]);

        $result = $backfill->apply(true, $this->backupDir);

        $this->assertSame(68, $result['applied']);
        $this->assertSame(2, $result['skipped']['supplier_backed']);
        $this->assertSame(68, Product::where('in_stock', false)->count());
        $this->assertTrue(Product::where('sku', $skus[0])->first()->in_stock);
        $this->assertCount(69, file($result['backup']), 'header + 68 rows');
        $this->assertSame(70, Product::where('price', 25999)->count(), 'no price touched');
    }

    public function test_artisan_command_dry_run_and_missing_backup(): void
    {
        $a = $this->catalogueProduct('DS-2CD2387G2-LU');

        $this->assertSame(0, Artisan::call('catalog:quote-only'));
        $this->assertStringContainsString('Would switch 1 product', Artisan::output());
        $this->assertTrue($a->fresh()->in_stock);

        $this->assertSame(1, Artisan::call('catalog:quote-only', ['--rollback' => true, '--backup' => $this->backupDir.'/nope.csv']));
    }

    public function test_quote_only_listing_has_no_add_to_cart_but_stays_visible_with_its_price(): void
    {
        $a = $this->catalogueProduct('QT-A');
        (new QuoteOnlyBackfill)->apply(true, $this->backupDir, ['QT-A']);
        $a = $a->fresh();

        $page = $this->get(route('products.show', $a))->assertOk();
        $page->assertSee('Request a Quote', false);
        $page->assertSee('REQUEST A QUOTE', false);
        $page->assertSee('25,999.00', false);
        $page->assertDontSee('Add to Cart', false);
        $page->assertDontSee('In Stock', false);

        $this->get(route('shop.index'))->assertOk()
            ->assertSee($a->name, false)
            ->assertDontSee('Add to Cart', false);

        $this->assertSame('Quoted lead time after confirmation', $a->deliveryEstimate());
    }

    public function test_direct_cart_post_and_checkout_refuse_quote_only_products(): void
    {
        $a = $this->catalogueProduct('QT-A');
        (new QuoteOnlyBackfill)->apply(true, $this->backupDir, ['QT-A']);
        $a = $a->fresh();

        $this->post(route('cart.add', $a), ['quantity' => 1])
            ->assertRedirect(route('b2b.quote', ['product' => $a->id]));
        $this->assertEmpty(session('cart', []));

        // Legacy request_quote specialist rows were still in_stock: also refused.
        $legacy = $this->catalogueProduct('QT-LEG', [
            'specifications' => ['Availability key' => 'request_quote'],
        ]);
        $this->post(route('cart.add', $legacy), ['quantity' => 1])
            ->assertRedirect(route('b2b.quote', ['product' => $legacy->id]));

        // A cart that already holds it cannot go to checkout.
        $this->withSession(['cart' => [$a->id => 1]])
            ->get(route('checkout.index'))
            ->assertRedirect(route('cart.index'));
    }

    public function test_quote_only_listings_are_left_out_of_the_shopping_and_marketplace_feeds(): void
    {
        $a = $this->catalogueProduct('QT-A', ['short_description' => 'Business laptop with plenty of detail for the feed.']);
        $kept = $this->catalogueProduct('QT-KEEP', [
            'manage_stock' => true, 'stock_quantity' => 3,
            'short_description' => 'Business laptop with plenty of detail for the feed.',
        ]);
        (new QuoteOnlyBackfill)->apply(true, $this->backupDir, ['QT-A']);
        $a = $a->fresh();

        $this->assertContains('no_price', $a->googleMerchantIssues());
        $this->assertFalse($a->isGoogleMerchantEligible());
        $this->assertContains('quote_only', $a->bobShopBulkloadIssues());
        $this->assertFalse($a->isBobShopBulkloadEligible());
        $this->assertFalse($a->isBobShopEligible());

        Cache::flush();
        $feeds = app(FeedService::class);
        File::deleteDirectory(storage_path('app/feeds'));
        $google = $feeds->googleMerchantXml();
        $this->assertStringNotContainsString('QT-A', $google);
        $this->assertNotContains('no_price', $kept->fresh()->googleMerchantIssues());
        $this->assertStringNotContainsString('QT-A,', $feeds->bobShopBulkloadCsv());
        $this->assertStringContainsString('QT-KEEP', $feeds->bobShopBulkloadCsv());
        File::deleteDirectory(storage_path('app/feeds'));

        $schema = $a->toSchemaArray();
        $this->assertArrayNotHasKey('price', $schema['offers'] ?? []);
    }

    public function test_quote_flag_releases_itself_when_a_supplier_sync_manages_real_stock(): void
    {
        $a = $this->catalogueProduct('QT-A');
        (new QuoteOnlyBackfill)->apply(true, $this->backupDir, ['QT-A']);
        $this->assertTrue($a->fresh()->isQuoteOnly());

        // What a supplier sync writes once it matches the product.
        DB::table('products')->where('id', $a->id)->update([
            'manage_stock' => 1, 'stock_quantity' => 6, 'in_stock' => 1,
        ]);

        $a = $a->fresh();
        $this->assertFalse($a->isQuoteOnly());
        $this->assertNull($a->availabilityKey());
        $this->assertTrue($a->isAvailable());
        $this->assertSame('In Stock', $a->availabilityLabel());
    }

    public function test_quote_only_listing_is_not_hidden_as_stale_out_of_stock(): void
    {
        $a = $this->catalogueProduct('QT-A', ['updated_at' => now()->subDays(200), 'last_in_stock_at' => now()->subDays(200)]);
        (new QuoteOnlyBackfill)->apply(true, $this->backupDir, ['QT-A']);

        $this->assertFalse(CatalogOosPolicy::isOutOfStock($a->fresh()));
        $this->assertTrue(CatalogOosPolicy::isEligible($a->fresh()));
    }

    public function test_target_range_sync_creates_quote_only_and_never_clobbers_supplier_stock_or_price(): void
    {
        $service = app(TargetRangeCatalogService::class);

        // A catalogue SKU a supplier sync has already matched and priced.
        $supplier = Product::factory()->create([
            'sku' => 'RUTX50',
            'name' => 'Teltonika RUTX50 5G Industrial Router Dual SIM',
            'slug' => 'supplier-rutx50',
            'brand' => 'Teltonika',
            'price' => 10400,
            'cost_price' => 8900,
            'manage_stock' => true,
            'stock_quantity' => 7,
            'in_stock' => true,
            'specifications' => ['Urban Focus range' => 'Target range'],
        ]);

        $first = $service->sync();
        $this->assertSame(8, $first['created']);

        foreach (Product::where('id', '!=', $supplier->id)->get() as $created) {
            $this->assertFalse($created->in_stock, $created->sku);
            $this->assertSame(0, (int) $created->stock_quantity, $created->sku);
            $this->assertFalse((bool) $created->manage_stock, $created->sku);
            $this->assertTrue($created->isQuoteOnly(), $created->sku);
            $this->assertTrue((bool) $created->is_oos_listable, $created->sku);
        }

        $supplier = $supplier->fresh();
        $this->assertSame(10400.0, (float) $supplier->price, 'supplier price kept');
        $this->assertSame(7, (int) $supplier->stock_quantity);
        $this->assertTrue($supplier->in_stock);
        $this->assertTrue($supplier->isAvailable());
        $this->assertFalse($supplier->isQuoteOnly());

        // Re-running the sync keeps every guard in place.
        $service->sync();
        $this->assertTrue(Product::where('sku', 'RUTX50')->first()->isAvailable());
        $this->assertSame(10400.0, (float) Product::where('sku', 'RUTX50')->value('price'));
        $this->assertSame(8, Product::where('id', '!=', $supplier->id)->get()->filter->isQuoteOnly()->count());
    }

    public function test_catalogue_refresh_keeps_a_quote_flag_when_it_rewrites_specifications(): void
    {
        $service = app(TargetRangeCatalogService::class);
        $service->sync();
        $product = Product::where('sku', 'RUTX50')->firstOrFail();
        $this->assertTrue($product->isQuoteOnly());

        // Force a copy refresh.
        $product->update(['description' => 'Old copy', 'short_description' => 'Old']);
        $service->sync();

        $product = $product->fresh();
        $this->assertTrue($product->isQuoteOnly());
        $this->assertFalse($product->in_stock);
        $this->assertSame(CatalogStockGuard::REASON_VALUE, $product->specifications[CatalogStockGuard::REASON_SPEC]);
    }

    public function test_high_margin_sync_does_not_reprice_or_relabel_a_supplier_backed_match(): void
    {
        $existing = Product::factory()->create([
            'sku' => 'UF-TEST-HM-A',
            'name' => 'Existing supplier tester',
            'slug' => 'existing-supplier-tester',
            'price' => 2000,
            'manage_stock' => true,
            'stock_quantity' => 9,
            'in_stock' => true,
            'supplier_name' => 'SomeDealer',
            'specifications' => [],
        ]);

        $result = app(HighMarginCatalogService::class)->sync();
        $this->assertSame(0, $result['errors']);

        $existing = $existing->fresh();
        $this->assertSame(2000.0, (float) $existing->price);
        $this->assertSame(9, (int) $existing->stock_quantity);
        $this->assertTrue($existing->in_stock);
        $this->assertNull($existing->availabilityKey());
        $this->assertFalse($existing->isQuoteOnly());

        // The other fixture row is new: request a quote.
        $new = Product::where('sku', '!=', 'UF-TEST-HM-A')->where('sku', 'like', 'UF-TEST-HM%')->first();
        $this->assertNotNull($new);
        $this->assertTrue($new->isQuoteOnly());
        $this->assertFalse($new->in_stock);
    }

    public function test_guard_flags_supplier_signals(): void
    {
        $this->assertFalse(CatalogStockGuard::isSupplierBacked((new Product)->forceFill(['cost_price' => 500, 'in_stock' => true])));
        $this->assertTrue(CatalogStockGuard::isSupplierBacked((new Product)->forceFill(['manage_stock' => true])));
        $this->assertTrue(CatalogStockGuard::isSupplierBacked((new Product)->forceFill(['supplier_cost_price' => 12.5])));
        $this->assertTrue(CatalogStockGuard::isSupplierBacked((new Product)->forceFill(['supplier_sku' => 'X-1'])));
    }
}
