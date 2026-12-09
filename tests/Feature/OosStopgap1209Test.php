<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Services\OosStopgap1209;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OosStopgap1209Test extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/uf-oos1209-'.uniqid();
        @mkdir($this->dir, 0775, true);
        config(['black_friday.ends_at' => '2020-01-01 00:00:00']);
    }

    private function product(string $sku, array $attrs = []): Product
    {
        $cat = Category::query()->first() ?? Category::create(['name' => 'Laptops', 'slug' => 'laptops', 'is_active' => true]);

        return Product::create(array_merge([
            'category_id' => $cat->id,
            'name' => 'Item '.$sku,
            'slug' => 'item-'.strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $sku)),
            'sku' => $sku,
            'price' => 37800,
            'cost_price' => 0,
            'stock_quantity' => 0,
            'manage_stock' => false,
            'in_stock' => true,
            'is_active' => true,
        ], $attrs));
    }

    public function test_committed_sku_list_has_the_dell_and_no_duplicates(): void
    {
        $skus = (new OosStopgap1209)->skus();
        $this->assertContains('BTO203_PA14250', $skus);
        $this->assertCount(50, $skus);
        $this->assertSame(count($skus), count(array_unique(array_map('strtoupper', $skus))));
        $this->assertNotContains('ZEPER/1UBP/B', $skus); // Pinnacle has stock
        foreach ($skus as $s) {
            $this->assertIsString($s);
        }
    }

    public function test_dry_run_changes_nothing(): void
    {
        $p = $this->product('BTO203_PA14250');
        $r = (new OosStopgap1209)->apply(false, $this->dir, ['BTO203_PA14250']);
        $this->assertSame(1, $r['applied']);
        $this->assertTrue((bool) $p->fresh()->in_stock);
        $this->assertSame([], glob($this->dir.'/*.csv'));
    }

    public function test_apply_marks_out_of_stock_keeps_published_and_price_and_writes_backup(): void
    {
        $a = $this->product('BTO203_PA14250');
        $b = $this->product('900124', ['manage_stock' => true, 'stock_quantity' => 7, 'price' => 450]);
        $gone = $this->product('ALREADY-OOS', ['in_stock' => false]);
        $hidden = $this->product('DRAFT-1', ['is_active' => false]);

        $r = (new OosStopgap1209)->apply(true, $this->dir, ['BTO203_PA14250', '900124', 'ALREADY-OOS', 'DRAFT-1', 'NOPE']);

        $this->assertSame(2, $r['applied']);
        $this->assertSame(['already_out_of_stock' => 1, 'not_published' => 1, 'not_found' => 1], $r['skipped']);
        foreach ([$a, $b] as $p) {
            $f = $p->fresh();
            $this->assertFalse((bool) $f->in_stock);
            $this->assertSame(0, (int) $f->stock_quantity);
            $this->assertTrue((bool) $f->is_active);
            $this->assertFalse($f->isAvailable());
            $this->assertNull($f->deleted_at);
        }
        $this->assertEquals(37800, (float) $a->fresh()->price);
        $this->assertEquals(450, (float) $b->fresh()->price);
        $this->assertTrue((bool) $hidden->fresh()->in_stock);
        $this->assertFalse((bool) $hidden->fresh()->is_active);
        $this->assertFileExists($r['backup']);
        $this->assertStringContainsString('oos1209_backup_', basename($r['backup']));

        // Product page: out of stock + ETA enquiry, no add to cart.
        $this->get(route('products.show', $a->fresh()))
            ->assertOk()
            ->assertSee('oos-quote', false)
            ->assertSee('sales@urbanfocus.co.za', false)
            ->assertDontSee('Add to Cart');
    }

    public function test_numeric_sku_is_matched_as_string(): void
    {
        $p = $this->product('900124');
        $r = (new OosStopgap1209)->apply(true, $this->dir, ['900124']);
        $this->assertSame(1, $r['applied']);
        $this->assertFalse((bool) $p->fresh()->in_stock);
    }

    public function test_active_black_friday_offer_item_is_skipped(): void
    {
        $p = $this->product('BF-1');
        $this->mock(\App\Services\BlackFridaySpecialService::class, function ($m) {
            $m->shouldReceive('isActiveOfferItem')->andReturn(true);
        });
        $r = (new OosStopgap1209)->apply(true, $this->dir, ['BF-1']);
        $this->assertSame(0, $r['applied']);
        $this->assertSame(['black_friday_active' => 1], $r['skipped']);
        $this->assertTrue((bool) $p->fresh()->in_stock);
    }

    public function test_rollback_restores_but_never_undoes_a_later_restock(): void
    {
        $a = $this->product('BTO203_PA14250');
        $b = $this->product('900124', ['manage_stock' => true, 'stock_quantity' => 7]);
        $step = new OosStopgap1209;
        $r = $step->apply(true, $this->dir, ['BTO203_PA14250', '900124']);

        // A supplier sync restocks 900124 after the stopgap.
        DB::table('products')->where('id', $b->id)->update(['stock_quantity' => 3, 'in_stock' => true]);

        $dry = $step->rollback(false, $r['backup']);
        $this->assertSame(1, $dry['restored']);
        $this->assertFalse((bool) $a->fresh()->in_stock);

        $out = $step->rollback(true, $r['backup']);
        $this->assertSame(1, $out['restored']);
        $this->assertSame(1, $out['skipped']);
        $this->assertTrue((bool) $a->fresh()->in_stock);
        $this->assertSame(3, (int) $b->fresh()->stock_quantity);
    }

    public function test_command_dry_run_and_rollback_without_backup(): void
    {
        $this->product('BTO203_PA14250');
        $this->artisan('catalog:oos-stopgap-1209')->expectsOutputToContain('Would mark')->assertExitCode(0);
        $this->assertTrue((bool) Product::where('sku', 'BTO203_PA14250')->first()->in_stock);
        $this->artisan('catalog:oos-stopgap-1209', ['--rollback' => true, '--backup' => $this->dir.'/none.csv'])->assertExitCode(1);
    }
}
