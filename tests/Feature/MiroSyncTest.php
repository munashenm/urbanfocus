<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class MiroSyncTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('app/miro-test-'.uniqid());
        mkdir($this->dir, 0775, true);
        config([
            'miro.storage_dir' => $this->dir,
            'miro.max_file_age_hours' => 336,
            'miro.max_oos_fraction' => 0.30,
            'miro.max_price_change' => 0.40,
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function test_stock_updates_and_a_below_floor_price_is_raised_when_cost_is_present(): void
    {
        Cache::put('feeds.google-merchant.xml', 'stale', 60);
        $product = Product::factory()->create([
            'sku' => 'MIRO-1',
            'supplier_name' => 'MiRO',
            'price' => 100,
            'stock_quantity' => 1,
            'in_stock' => true,
        ]);
        $this->writeCsv("sku,qty,cost_excl\nMIRO-1,6,100\n");

        $this->assertSame(0, Artisan::call('miro:sync', ['--file' => $this->dir.'/pricelist.csv']));

        $product->refresh();
        $this->assertSame(6, $product->stock_quantity);
        $this->assertGreaterThan(100, (float) $product->price);
        $this->assertFalse(Cache::has('feeds.google-merchant.xml'));
        $this->assertStringNotContainsString('cost_excl', (string) file_get_contents($this->dir.'/last_sync_report.txt'));
    }

    public function test_price_is_not_lowered_or_touched_without_a_cost(): void
    {
        $product = Product::factory()->create([
            'sku' => 'MIRO-2',
            'supplier_name' => 'MiRO',
            'price' => 900,
            'stock_quantity' => 2,
            'in_stock' => true,
        ]);
        foreach (['3', '4', '5'] as $suffix) {
            Product::factory()->create([
                'sku' => 'MIRO-'.$suffix,
                'supplier_name' => 'MiRO',
                'price' => 900,
                'stock_quantity' => 2,
                'in_stock' => true,
            ]);
        }
        $this->writeCsv("sku,stock\nMIRO-2,0\nMIRO-3,2\nMIRO-4,2\nMIRO-5,2\n");

        Artisan::call('miro:sync', ['--file' => $this->dir.'/pricelist.csv']);

        $product->refresh();
        $this->assertSame('900.00', $product->price);
        $this->assertSame(0, (int) $product->stock_quantity);
        $this->assertFalse($product->in_stock);
    }

    public function test_mass_out_of_stock_is_a_safety_stop(): void
    {
        foreach (['A' => 4, 'B' => 2, 'C' => 1] as $sku => $qty) {
            Product::factory()->create([
                'sku' => 'MIRO-'.$sku,
                'supplier_name' => 'MiRO',
                'price' => 500,
                'stock_quantity' => $qty,
                'in_stock' => true,
            ]);
        }
        $this->writeCsv("sku,qty\nMIRO-A,0\nMIRO-B,0\nMIRO-C,3\n");

        $this->assertSame(1, Artisan::call('miro:sync', ['--file' => $this->dir.'/pricelist.csv']));
        $this->assertSame(4, Product::where('sku', 'MIRO-A')->value('stock_quantity'));
    }

    public function test_a_stale_file_is_refused(): void
    {
        Product::factory()->create([
            'sku' => 'MIRO-OLD',
            'supplier_name' => 'MiRO',
            'price' => 400,
            'stock_quantity' => 2,
            'in_stock' => true,
        ]);
        $path = $this->writeCsv("sku,qty\nMIRO-OLD,9\n");
        touch($path, time() - 400 * 86400);

        $this->assertSame(1, Artisan::call('miro:sync', ['--file' => $path]));
        $this->assertSame(2, Product::where('sku', 'MIRO-OLD')->value('stock_quantity'));
    }

    private function writeCsv(string $body): string
    {
        $path = $this->dir.'/pricelist.csv';
        file_put_contents($path, $body);

        return $path;
    }
}
