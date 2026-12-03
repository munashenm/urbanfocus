<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\ProductPricingService;
use App\Services\TargetRangeCatalogService;
use App\Services\TargetRangeListingCopy;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TargetRangeCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'social-posting.enabled' => false,
            'catalog.target_range_path' => base_path('tests/fixtures/target-range-sample.json'),
        ]);
    }

    public function test_creates_missing_target_range_products_at_street_prices(): void
    {
        $result = app(TargetRangeCatalogService::class)->sync();

        $this->assertSame(9, $result['created']);
        $this->assertSame(0, $result['skipped']);
        $this->assertSame(0, $result['updated']);
        $this->assertSame(0, $result['errors']);

        $router = Product::where('sku', 'RUTX50')->first();
        $this->assertNotNull($router);
        $this->assertSame(12000.0, (float) $router->price);
        $this->assertFalse($router->manage_stock);
        // No supplier backs a catalogue row: request a quote, never In Stock.
        $this->assertFalse($router->in_stock);
        $this->assertSame(0, $router->stock_quantity);
        $this->assertTrue($router->isQuoteOnly());
        $this->assertSame('REQUEST A QUOTE', $router->availabilityLabel());
        $this->assertTrue((bool) $router->is_oos_listable);
        $this->assertSame(12000.0, (float) $router->price);
        $this->assertSame('Teltonika', $router->brand);
        $this->assertTrue($router->images()->exists());
        $this->assertSame(
            TargetRangeCatalogService::CATALOG_RANGE_SPEC_VALUE,
            $router->specifications[TargetRangeCatalogService::CATALOG_RANGE_SPEC_KEY] ?? null
        );
    }

    public function test_skips_existing_sku_and_does_not_duplicate(): void
    {
        Product::factory()->create([
            'sku' => 'AD3U3ET',
            'name' => 'HP EliteBook 8 G1i 16 already listed',
            'slug' => 'existing-elitebook-16',
            'brand' => 'HP',
        ]);

        $result = app(TargetRangeCatalogService::class)->sync();

        $this->assertSame(8, $result['created']);
        $this->assertSame(1, $result['updated']);
        $this->assertSame(0, $result['skipped']);
        $this->assertSame(1, Product::where('sku', 'AD3U3ET')->count());
        $this->assertStringContainsString('Technical specifications', (string) Product::where('sku', 'AD3U3ET')->first()?->description);
    }

    public function test_backfills_a_photo_when_an_existing_match_has_none(): void
    {
        $product = Product::factory()->create([
            'sku' => 'RUTX50',
            'name' => 'Teltonika RUTX50 already listed',
            'slug' => 'existing-rutx50',
            'brand' => 'Teltonika',
        ]);

        $result = app(TargetRangeCatalogService::class)->sync();

        $this->assertSame(8, $result['created']);
        $this->assertGreaterThan(0, $result['imaged']);
        $this->assertTrue($product->fresh()->images()->exists());
    }

    public function test_attaches_photos_when_web_root_is_separate_from_laravel_public(): void
    {
        $emptyPublic = sys_get_temp_dir().'/uf-public-html-'.uniqid();
        mkdir($emptyPublic.'/images', 0755, true);
        $this->app->usePublicPath($emptyPublic);

        $result = app(TargetRangeCatalogService::class)->sync();
        $router = Product::where('sku', 'RUTX50')->first();

        $this->assertSame(9, $result['created']);
        $this->assertGreaterThan(0, $result['imaged']);
        $this->assertNotNull($router);
        $this->assertTrue($router->images()->exists());
        $this->assertFileExists($emptyPublic.'/images/target-range/tr-5g-router.jpg');
    }

    public function test_skips_existing_name_match_with_a_different_sku(): void
    {
        Product::factory()->create([
            'sku' => 'U7-PRO-EU',
            'name' => 'Ubiquiti UniFi U7 Pro Wi-Fi 7 AP',
            'slug' => 'existing-u7-pro',
            'brand' => 'Ubiquiti',
        ]);

        $result = app(TargetRangeCatalogService::class)->sync();

        $this->assertSame(8, $result['created']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(0, Product::where('sku', 'U7-PRO')->count());
    }

    public function test_does_not_treat_sibling_models_as_duplicates(): void
    {
        $result = app(TargetRangeCatalogService::class)->sync();

        $this->assertSame(9, $result['created']);
        $this->assertNotNull(Product::where('sku', 'U7-PRO')->first());
        $this->assertNotNull(Product::where('sku', 'U7-PRO-MAX')->first());
        $this->assertNotNull(Product::where('sku', '21QC001HZA')->first());
        $this->assertNotNull(Product::where('sku', '21QC000YZA')->first());
        $this->assertNotNull(Product::where('sku', 'RALLY-BAR')->first());
        $this->assertNotNull(Product::where('sku', 'RALLY-BAR-MINI')->first());
    }

    public function test_dry_run_does_not_write_products(): void
    {
        $result = app(TargetRangeCatalogService::class)->sync(dryRun: true);

        $this->assertSame(9, $result['created']);
        $this->assertSame(0, Product::count());
    }

    public function test_artisan_command_dry_run_reports_without_creating(): void
    {
        $this->artisan('catalog:sync-target-range', ['--dry-run' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('would be created');

        $this->assertSame(0, Product::count());
    }

    public function test_street_price_survives_pricing_apply_after_fee_buffer(): void
    {
        app(TargetRangeCatalogService::class)->sync();

        $product = Product::where('sku', 'RUTX50')->firstOrFail();
        $pricing = new ProductPricingService;

        $this->assertTrue($pricing->applyToProduct($product->fresh()));
        $this->assertSame(12000.0, (float) $product->fresh()->price);
    }

    public function test_full_catalog_creates_one_hundred_unique_products_then_skips_on_rerun(): void
    {
        config(['catalog.target_range_path' => database_path('data/target-range-products.json')]);

        $service = app(TargetRangeCatalogService::class);
        $first = $service->sync();

        $this->assertSame(0, $first['errors']);
        $this->assertSame(100, $first['created']);
        $this->assertSame(100, Product::count());
        $this->assertSame(100, Product::query()->distinct()->count('sku'));
        $this->assertSame(100, Product::has('images')->count());

        $second = app(TargetRangeCatalogService::class)->sync();

        $this->assertSame(0, $second['created']);
        $this->assertSame(0, $second['updated']);
        $this->assertSame(100, $second['skipped']);
        $this->assertSame(100, Product::count());
    }

    public function test_reprices_previously_added_catalog_products_with_ten_percent_topup(): void
    {
        $product = Product::factory()->create([
            'sku' => 'RUTX50',
            'name' => 'Teltonika RUTX50 5G Industrial Router Dual SIM',
            'slug' => 'existing-rutx50-street',
            'brand' => 'Teltonika',
            'price' => 10400,
            'cost_price' => 8900,
            // A listing the catalogue created itself: no supplier-managed stock.
            'manage_stock' => false,
            'stock_quantity' => 0,
        ]);

        $result = app(TargetRangeCatalogService::class)->sync();

        $this->assertSame(8, $result['created']);
        $this->assertSame(1, $result['updated']);
        $this->assertSame(0, $result['skipped']);
        $this->assertSame(12000.0, (float) $product->fresh()->price);
        $this->assertGreaterThan(0, (float) $product->fresh()->cost_price);
        $this->assertSame(
            TargetRangeCatalogService::CATALOG_RANGE_SPEC_VALUE,
            $product->fresh()->specifications[TargetRangeCatalogService::CATALOG_RANGE_SPEC_KEY] ?? null
        );
    }

    public function test_does_not_reprice_preexisting_store_skus_that_are_not_ours(): void
    {
        $product = Product::factory()->create([
            'sku' => 'AD3U3ET',
            'name' => 'HP EliteBook 8 G1i 16 already listed',
            'slug' => 'existing-elitebook-16',
            'brand' => 'HP',
            'price' => 1999,
        ]);

        $result = app(TargetRangeCatalogService::class)->sync();

        $this->assertSame(8, $result['created']);
        $this->assertSame(1, $result['updated']);
        $this->assertSame(0, $result['skipped']);
        $this->assertSame(1999.0, (float) $product->fresh()->price);
        $this->assertStringContainsString('Technical specifications', (string) $product->fresh()->description);
    }

    public function test_admin_catalog_page_loads_with_target_range_card(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $admin->syncRoles(['super-admin']);

        $this->actingAs($admin)
            ->get(route('admin.catalog.index'))
            ->assertOk()
            ->assertSee('Add target-range products', false)
            ->assertSee('Preview (no changes)', false)
            ->assertSee('Add missing products / update prices', false);
    }

    public function test_admin_can_preview_and_add_target_range_without_artisan(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $admin->syncRoles(['super-admin']);

        $this->actingAs($admin)
            ->post(route('admin.catalog.sync-target-range-preview'))
            ->assertRedirect();

        $this->assertSame(0, Product::count());

        $this->actingAs($admin)
            ->from(route('admin.catalog.index'))
            ->post(route('admin.catalog.sync-target-range'))
            ->assertRedirect(route('admin.catalog.index'))
            ->assertSessionHas('success');

        $this->assertSame(9, Product::count());
        $this->assertNotNull(Product::where('sku', 'RUTX50')->first());
    }

    public function test_writes_professional_seo_copy_on_create_and_refresh(): void
    {
        $result = app(TargetRangeCatalogService::class)->sync();
        $this->assertSame(9, $result['created']);

        $router = Product::where('sku', 'RUTX50')->firstOrFail();
        $html = (string) $router->description;

        $this->assertGreaterThan(400, strlen(strip_tags($html)));
        $this->assertStringContainsString('Teltonika RUTX50', $html);
        $this->assertStringContainsString('<h3>Key features</h3>', $html);
        $this->assertStringContainsString('<h3>Ideal applications</h3>', $html);
        $this->assertStringContainsString('<h3>Technical specifications</h3>', $html);
        $this->assertStringContainsString('5G', $html);
        $this->assertStringNotContainsString('Paystack', $html);
        $this->assertStringNotContainsString('under-quote', $html);
        $this->assertStringNotContainsString('card fee', $html);
        $this->assertStringNotContainsString('FirstShop', $html);
        $this->assertStringNotContainsString('markup', $html);
        $this->assertStringNotContainsString('undercut', $html);
        $this->assertNotEmpty($router->meta_title);
        $this->assertNotEmpty($router->meta_description);
        $this->assertLessThanOrEqual(70, mb_strlen((string) $router->meta_title));
        $this->assertLessThanOrEqual(160, mb_strlen((string) $router->meta_description));
        $this->assertStringContainsString('5G', (string) $router->short_description);

        $router->update([
            'description' => '<p>Old thin copy.</p>',
            'short_description' => 'Thin',
            'meta_description' => 'Old',
        ]);

        $again = app(TargetRangeCatalogService::class)->sync();
        $this->assertSame(1, $again['updated']);
        $this->assertGreaterThan(400, strlen(strip_tags((string) $router->fresh()->description)));
        $this->assertStringContainsString('Technical specifications', (string) $router->fresh()->description);
        $this->assertStringContainsString('Key features', (string) $router->fresh()->description);
    }

    public function test_description_matches_spec_sheet_layout_like_distributor_listings(): void
    {
        $html = app(TargetRangeListingCopy::class)->descriptionHtml([
            'sku' => 'P16-RTX',
            'name' => 'Lenovo ThinkPad P16 RTX Workstation Win 11 Pro',
            'brand' => 'Lenovo',
            'category_path' => 'computing-office/laptops',
            'short_description' => 'ThinkPad P16 RTX workstation for CAD and GIS.',
        ]);

        $this->assertStringContainsString('<h3>Key features</h3>', $html);
        $this->assertStringContainsString('<h3>Ideal applications</h3>', $html);
        $this->assertStringContainsString('<h3>Technical specifications</h3>', $html);
        $this->assertStringContainsString('NVIDIA RTX', $html);
        $this->assertStringContainsString('Windows 11 Pro', $html);
        $this->assertStringContainsString('CAD/CAM', $html);
        $this->assertStringNotContainsString('Urban Focus is a South African B2B', $html);
    }

    public function test_every_target_range_sku_gets_a_spec_sheet_description(): void
    {
        config(['catalog.target_range_path' => database_path('data/target-range-products.json')]);

        $copy = app(TargetRangeListingCopy::class);
        $items = app(TargetRangeCatalogService::class)->items();
        $this->assertCount(100, $items);

        foreach ($items as $item) {
            $html = $copy->descriptionHtml($item);
            $this->assertStringContainsString('<h3>Key features</h3>', $html, $item['sku']);
            $this->assertStringContainsString('<h3>Ideal applications</h3>', $html, $item['sku']);
            $this->assertStringContainsString('<h3>Technical specifications</h3>', $html, $item['sku']);
            $this->assertStringContainsString((string) $item['name'], $html, $item['sku']);
            $this->assertGreaterThan(300, strlen(strip_tags($html)), $item['sku']);
        }

        $result = app(TargetRangeCatalogService::class)->sync();
        $this->assertSame(100, $result['created']);
        $this->assertSame(100, Product::where('description', 'like', '%Technical specifications%')->count());
        $this->assertSame(100, Product::where('description', 'like', '%Key features%')->count());
    }
}
