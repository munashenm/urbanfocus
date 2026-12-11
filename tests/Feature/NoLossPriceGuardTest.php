<?php

namespace Tests\Feature;

use App\Console\Commands\AstrumImportNew;
use App\Console\Commands\PinnacleImportNew;
use App\Console\Commands\SyncEsquireStock;
use App\Console\Commands\SyncSyntechStock;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\PriceFloor;
use App\Services\ProductImportService;
use App\Services\RepricingService;
use App\Services\Suppliers\MultiSupplierResolver;
use App\Support\SupplierSchedule;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class NoLossPriceGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_supplier_tier_prices_stay_above_the_floor(): void
    {
        $floor = app(PriceFloor::class);
        $syntech = app(SyncSyntechStock::class);
        $esquire = app(SyncEsquireStock::class);

        foreach ([25, 100, 800, 5000] as $cost) {
            $this->assertGreaterThanOrEqual($floor->minimum($cost), $syntech->floorPrice($cost, 0.30, 0));
            $this->assertGreaterThanOrEqual($floor->minimum($cost), $esquire->floorPrice($cost, 0.25));
        }
    }

    public function test_prices_apply_clamps_a_below_floor_target(): void
    {
        $product = Product::factory()->create([
            'sku' => 'FLOOR-APPLY',
            'supplier_name' => 'Syntech',
            'supplier_cost_price' => 1000,
            'price' => 5000,
        ]);
        $path = tempnam(sys_get_temp_dir(), 'prices');
        file_put_contents($path, "SKU,target_price_incl\nFLOOR-APPLY,50\n");

        $this->assertSame(0, Artisan::call('prices:apply', ['csv' => $path]));

        $product->refresh();
        $floor = app(PriceFloor::class)->minimum(1000);
        $this->assertSame($floor, (float) $product->price);
        $this->assertGreaterThan(50, (float) $product->price);
    }

    public function test_prices_apply_does_not_lower_when_cost_is_unknown(): void
    {
        $product = Product::factory()->create([
            'sku' => 'NO-COST',
            'price' => 800,
        ]);
        $path = tempnam(sys_get_temp_dir(), 'prices');
        file_put_contents($path, "SKU,target_price_incl\nNO-COST,100\n");

        Artisan::call('prices:apply', ['csv' => $path]);

        $this->assertSame('800.00', $product->fresh()->price);
    }

    public function test_api_rejects_a_price_under_the_floor_and_a_blind_decrease(): void
    {
        Setting::set('api_key', 'test-api-key', 'api');
        $headers = ['Authorization' => 'Bearer test-api-key'];
        $priced = Product::factory()->create([
            'sku' => 'API-COST',
            'supplier_cost_price' => 1000,
            'price' => 5000,
        ]);
        $bare = Product::factory()->create([
            'sku' => 'API-BARE',
            'price' => 500,
        ]);

        $this->patchJson('/api/store/products/API-COST/price', ['unitPriceCents' => 100], $headers)
            ->assertStatus(422)
            ->assertJsonFragment(['error' => app(PriceFloor::class)->rejection(1, 1000, 5000, 'API-COST', 'api')]);
        $this->assertSame('5000.00', $priced->fresh()->price);

        $this->patchJson('/api/store/products/API-BARE/price', ['unitPriceCents' => 1000], $headers)
            ->assertStatus(422);
        $this->assertSame('500.00', $bare->fresh()->price);
    }

    public function test_admin_save_rejects_a_loss_when_cost_is_entered(): void
    {
        $admin = $this->admin();
        $product = Product::factory()->create([
            'name' => 'Floor switch',
            'price' => 2500,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.products.edit', $product))
            ->put(route('admin.products.update', $product), [
                'name' => 'Floor switch',
                'price' => 100,
                'cost_price' => 1000,
                'stock_quantity' => 2,
                'publication_status' => 'published',
            ])
            ->assertSessionHasErrors('price');

        $this->assertSame('2500.00', $product->fresh()->price);
    }

    public function test_multi_supplier_result_is_not_under_the_floor(): void
    {
        $resolver = app(MultiSupplierResolver::class);
        $product = (object) [
            'price' => 620,
            'sale_price' => null,
            'cost_price' => 100,
            'stock_quantity' => 2,
            'in_stock' => true,
            'price_locked_at' => null,
        ];
        $offers = [[
            'supplier' => 'astrum',
            'cost_excl' => 480,
            'stock_qty' => 3,
            'feed_updated_at' => Carbon::now(),
        ]];
        $result = $resolver->resolve(
            $product,
            $offers,
            Carbon::now(),
            false,
            config('suppliers.sources'),
            config('suppliers.multi')
        );

        $this->assertGreaterThanOrEqual(app(PriceFloor::class)->minimum(480), $result['new_price']);
    }

    public function test_reprice_dry_run_writes_a_csv_and_does_not_change_the_price(): void
    {
        $product = Product::factory()->create([
            'sku' => 'REPRICE-1',
            'brand' => 'Securnix',
            'supplier_name' => 'Syntech',
            'supplier_cost_price' => 1000,
            'price' => 2000,
        ]);
        $locked = Product::factory()->create([
            'sku' => 'REPRICE-LOCK',
            'brand' => 'Securnix',
            'supplier_name' => 'Syntech',
            'supplier_cost_price' => 1000,
            'price' => 2200,
            'price_locked_at' => now(),
        ]);
        $outlier = Product::factory()->create([
            'sku' => '210-BMDW',
            'model_number' => 'P2722HE',
            'name' => 'Dell P2722HE 27 inch monitor',
            'supplier_name' => 'Syntech',
            'supplier_cost_price' => 4000,
            'price' => 20850,
        ]);

        $this->assertSame(0, Artisan::call('prices:reprice'));

        $this->assertSame('2000.00', $product->fresh()->price);
        $this->assertSame('2200.00', $locked->fresh()->price);
        $this->assertSame('20850.00', $outlier->fresh()->price);

        $plan = app(RepricingService::class);
        $open = $plan->plan($product->fresh(), false, false);
        $this->assertTrue($open['apply']);
        $this->assertGreaterThanOrEqual(app(PriceFloor::class)->minimum(1000), $open['new']);
        $this->assertLessThan(2000, $open['new']);

        $held = $plan->plan($locked->fresh(), false, false);
        $this->assertFalse($held['apply']);
        $this->assertSame('locked', $held['reason']);

        $review = $plan->plan($outlier->fresh(), false, false);
        $this->assertFalse($review['apply']);
        $this->assertSame('manual_review', $review['reason']);

        $files = glob(storage_path('app/reports/reprice-*.csv')) ?: [];
        $this->assertNotEmpty($files);
        $csv = (string) file_get_contents($files[array_key_last($files)]);
        $this->assertStringContainsString('sku,old,new,floor,reason', $csv);
        $this->assertStringContainsString('REPRICE-1', $csv);
        $this->assertStringNotContainsString('supplier_cost', $csv);
    }

    public function test_loss_check_fix_raises_only_below_floor_prices(): void
    {
        $low = Product::factory()->create([
            'sku' => 'LOSS-1',
            'supplier_name' => 'Astrum',
            'supplier_cost_price' => 1000,
            'price' => 100,
        ]);
        $unknown = Product::factory()->create([
            'sku' => 'LOSS-UNKNOWN',
            'price' => 50,
        ]);
        $high = Product::factory()->create([
            'sku' => '210-BMDW',
            'supplier_name' => 'Syntech',
            'supplier_cost_price' => 4000,
            'price' => 20850,
        ]);

        Artisan::call('prices:loss-check', ['--fix' => true]);

        $this->assertSame(app(PriceFloor::class)->minimum(1000), (float) $low->fresh()->price);
        $this->assertSame('50.00', $unknown->fresh()->price);
        $this->assertSame('20850.00', $high->fresh()->price);
    }

    public function test_csv_import_raises_a_marked_up_price_that_is_under_the_floor(): void
    {
        config([
            'pricing.markup_percent' => 40,
            'pricing.round_to' => 50,
            'pricing.round_mode' => 'up',
            'pricing.low_cost_threshold' => 20,
            'pricing.payment_fee_percent' => 0,
            'catalog.excluded_category_terms' => [],
            'catalog.excluded_product_terms' => [],
        ]);

        $result = app(ProductImportService::class)->evaluateRow([
            'name' => 'DC Male Connector',
            'sku' => 'DCW-FLOOR',
            'brand' => 'Securnix',
            'categories' => 'Cables',
            'images' => 'https://example.com/connector.jpg',
            'regular_price' => '4',
            'stock' => '4',
            'in_stock' => '1',
        ]);

        $this->assertSame('create', $result['action']);
        $this->assertSame(6.08, $result['retail_price']);
    }

    public function test_import_new_gate_is_a_version_flag_and_drafts_clear_the_floor(): void
    {
        $this->assertNull(app(PinnacleImportNew::class)->checkHashes());
        $this->assertNull(app(AstrumImportNew::class)->checkHashes());

        config(['imports.import_new_enabled' => false]);
        $this->assertNotNull(app(PinnacleImportNew::class)->checkHashes());

        config(['imports.import_new_enabled' => true, 'imports.import_new_version' => 99]);
        $this->assertStringContainsString('version', (string) app(AstrumImportNew::class)->checkHashes());

        config(['imports.import_new_version' => 1]);
        $floor = app(PriceFloor::class)->minimum(250);
        $this->assertGreaterThanOrEqual($floor, PinnacleImportNew::draftSellPrice(250));
    }

    public function test_supplier_syncs_are_not_scheduled_unless_the_flag_is_on(): void
    {
        $commands = collect(app(Schedule::class)->events())
            ->map(fn ($event) => ($event->command ?? '').' '.($event->expression ?? ''))
            ->implode("\n");

        $this->assertStringNotContainsString('syntech:sync', $commands);
        $this->assertStringNotContainsString('esquire:sync', $commands);
        $this->assertStringNotContainsString('pinnacle:sync', $commands);
        $this->assertStringNotContainsString('astrum:sync', $commands);
        $this->assertStringContainsString('pricing:run-pending', $commands);
        $this->assertStringContainsString('queue:work', $commands);
        $this->assertStringContainsString('merchant:feed-check', $commands);

        $enabled = new Schedule;
        config(['suppliers.schedule_syncs' => true]);
        SupplierSchedule::register($enabled);
        $enabledCommands = collect($enabled->events())
            ->map(fn ($event) => ($event->command ?? '').' '.($event->expression ?? ''))
            ->implode("\n");

        $this->assertStringContainsString('syntech:sync --missing-oos', $enabledCommands);
        $this->assertStringContainsString('25 */6 * * *', $enabledCommands);
        $this->assertStringContainsString('esquire:sync', $enabledCommands);
        $this->assertStringContainsString('45 */6 * * *', $enabledCommands);
        $this->assertStringContainsString('35 */6 * * *', $enabledCommands);
        $this->assertStringContainsString('10 */6 * * *', $enabledCommands);
    }

    private function admin(): User
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $admin->syncRoles(['super-admin']);

        return $admin;
    }
}
