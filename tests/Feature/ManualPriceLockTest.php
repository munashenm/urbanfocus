<?php

namespace Tests\Feature;

use App\Console\Commands\SyncAstrumStock;
use App\Models\Product;
use App\Services\ProductPricingService;
use App\Support\ManualPriceLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManualPriceLockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        ManualPriceLock::flush();
        config(['pricing.payment_fee_percent' => 0]);
    }

    public function test_guard_blocks_decrease_only_for_locked_products(): void
    {
        $locked = (object) ['price' => 500, 'price_locked_at' => now()];
        $free = (object) ['price' => 500, 'price_locked_at' => null];

        $this->assertSame(500.0, ManualPriceLock::guard($locked, 450));
        $this->assertSame(560.0, ManualPriceLock::guard($locked, 560)); // raises still allowed
        $this->assertSame(450.0, ManualPriceLock::guard($free, 450));
        $this->assertTrue(ManualPriceLock::blocks($locked, 450));
        $this->assertFalse(ManualPriceLock::blocks($locked, 560));
    }

    public function test_prices_apply_sets_the_lock(): void
    {
        $p = Product::factory()->create(['sku' => 'LOCK-TEST-1', 'price' => 300, 'sale_price' => null]);
        $same = Product::factory()->create(['sku' => 'LOCK-TEST-2', 'price' => 200, 'sale_price' => null]);
        $csv = tempnam(sys_get_temp_dir(), 'pa').'.csv';
        file_put_contents($csv, "SKU,target_price_incl\nLOCK-TEST-1,350\nLOCK-TEST-2,200\n");

        $this->artisan('prices:apply', ['csv' => $csv, '--dry-run' => true])->assertExitCode(0);
        $this->assertNull($p->fresh()->price_locked_at);

        $this->artisan('prices:apply', ['csv' => $csv])->assertExitCode(0);
        $this->assertSame(350.0, (float) $p->fresh()->price);
        $this->assertNotNull($p->fresh()->price_locked_at);
        $this->assertNotNull($same->fresh()->price_locked_at);
    }

    public function test_pricing_service_never_lowers_a_locked_price(): void
    {
        $product = Product::factory()->create([
            'name' => 'Dell Pro 15 Essential Intel Core i7 Professional',
            'brand' => 'Dell',
            'sku' => 'PV15250-RPLU-007-P',
            'cost_price' => 17821.43,
            'price' => 24950,
        ]);
        Product::whereKey($product->id)->update(['price_locked_at' => now()]);

        (new ProductPricingService)->applyToProduct($product->fresh());

        $this->assertSame(24950.0, (float) $product->fresh()->price);
    }

    public function test_astrum_sync_does_not_lower_locked_price_but_may_raise(): void
    {
        $cmd = app(SyncAstrumStock::class);
        $m = new \ReflectionMethod($cmd, 'priceUpdate');
        $m->setAccessible(true);
        $call = function (object $p, float $cost) use ($cmd, $m) {
            $s = ['price_raised' => 0, 'price_lowered' => 0, 'price_set' => 0, 'cost_updated' => 0, 'price_held_floor' => 0];
            $lists = [];
            $args = [$p, $cost, false, 0.40, &$s, &$lists, $p->sku];

            return $m->invokeArgs($cmd, $args);
        };

        $high = (object) ['sku' => 'A1', 'price' => 1000, 'cost_price' => 400, 'price_locked_at' => now()];
        $this->assertArrayNotHasKey('price', $call($high, 400.0));

        $unlocked = (object) ['sku' => 'A2', 'price' => 1000, 'cost_price' => 400, 'price_locked_at' => null];
        $this->assertLessThan(1000, $call($unlocked, 400.0)['price']);

        $low = (object) ['sku' => 'A3', 'price' => 450, 'cost_price' => 400, 'price_locked_at' => now()];
        $this->assertGreaterThan(450, $call($low, 400.0)['price']);
    }

    public function test_migration_backfills_job_skus(): void
    {
        $p = Product::factory()->create(['sku' => '910202', 'price' => 470]);
        $other = Product::factory()->create(['sku' => 'NOT-IN-JOBS-XYZ', 'price' => 470]);

        $migration = require base_path('database/migrations/2026_11_23_010000_add_price_locked_at_to_products.php');
        $migration->up();

        $this->assertNotNull($p->fresh()->price_locked_at);
        $this->assertNull($other->fresh()->price_locked_at);
    }
}
