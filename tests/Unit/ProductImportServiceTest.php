<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Models\ProductImage;
use App\Services\CatalogFilterService;
use App\Services\CategoryMapperService;
use App\Services\ImageService;
use App\Services\ProductImportService;
use App\Services\ProductPricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProductImportServiceTest extends TestCase
{
    use RefreshDatabase;

    private ProductImportService $import;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'catalog.it_category_heads' => ['Computer Memory', 'Networking-Active'],
            'catalog.it_category_exceptions' => ['Cable Clips'],
            'catalog.excluded_category_terms' => ['men shaver', 'pencil case'],
            'catalog.excluded_product_terms' => [],
            'catalog.pinnacle_category_roots' => ['computing', 'security', 'networking'],
            'catalog.excluded_pinnacle_roots' => ['on-promo'],
            'pricing.markup_percent' => 40,
            'pricing.round_to' => 50,
            'pricing.round_mode' => 'up',
            'pricing.low_cost_threshold' => 20,
            'pricing.payment_fee_percent' => 0,
        ]);

        $this->import = new ProductImportService(
            app(ImageService::class),
            new ProductPricingService,
            new CatalogFilterService,
            new CategoryMapperService,
        );
    }

    public function test_accepts_valid_it_row_with_image_and_price(): void
    {
        $result = $this->import->evaluateRow([
            'name' => 'Kingston 32GB DDR5 RAM',
            'category_head' => 'Computer Memory',
            'category' => 'DDR5',
            'categories' => 'Computer Memory > DDR5',
            'images' => 'https://example.com/ram.jpg',
            'regular_price' => '100',
            'sku' => 'KIN-DDR5-32',
            'brand' => 'Kingston',
        ]);

        $this->assertSame('create', $result['action']);
        $this->assertSame(100.0, $result['cost_price']);
        $this->assertSame(150.0, $result['retail_price']);
    }

    public function test_skips_non_it_category_head(): void
    {
        $result = $this->import->evaluateRow([
            'name' => 'Men Shaver Pro',
            'category_head' => 'Personal Care',
            'images' => 'https://example.com/shaver.jpg',
            'regular_price' => '50',
        ]);

        $this->assertSame('skip', $result['action']);
        $this->assertSame('non_it', $result['reason']);
    }

    public function test_skips_row_without_image_url(): void
    {
        $result = $this->import->evaluateRow([
            'name' => 'Network Switch',
            'sku' => 'USW-NOIMG',
            'brand' => 'Ubiquiti',
            'category_head' => 'Networking-Active',
            'regular_price' => '200',
            'images' => '',
        ]);

        $this->assertSame('skip', $result['action']);
        $this->assertSame('no_image', $result['reason']);
    }

    public function test_skips_row_without_cost_price(): void
    {
        $result = $this->import->evaluateRow([
            'name' => 'Network Switch',
            'sku' => 'USW-NOPRICE',
            'brand' => 'Ubiquiti',
            'category_head' => 'Networking-Active',
            'images' => 'https://example.com/switch.jpg',
            'regular_price' => '0',
        ]);

        $this->assertSame('skip', $result['action']);
        $this->assertSame('no_price', $result['reason']);
    }

    public function test_uses_cost_price_column_when_regular_price_empty(): void
    {
        $result = $this->import->evaluateRow([
            'name' => 'Patch Cable',
            'category_head' => 'Networking-Active',
            'images' => 'https://example.com/cable.jpg',
            'cost_price' => '75',
            'sku' => 'CBL-PATCH-1',
            'brand' => 'Generic',
        ]);

        $this->assertSame('create', $result['action']);
        $this->assertSame(75.0, $result['cost_price']);
        $this->assertSame(150.0, $result['retail_price']);
    }

    public function test_accepts_pinnacle_computing_row(): void
    {
        $data = $this->import->normalizeImportRow([
            'sku' => 'SDCZ50-032G-B35',
            'name' => 'Sandisk Cruzer Blade 32GB USB-A Flash Drive',
            'brand' => 'Sandisk',
            'category_tree' => 'computing/storage/flash',
            'images' => 'https://www.pinnacle.co.za/media/catalog/product/usb.jpg',
            'regular_price' => '138.45',
            'stock' => '3274',
            'barcode' => '619659069193',
            'top_cat' => 'FLASH DRIVE',
            'highlight_feature_1_option' => 'Storage Capacity',
            'highlight_feature_1_value' => '32GB',
        ]);

        $this->assertSame('Computing > Storage > Flash', $data['categories']);
        $this->assertSame('pinnacle', $data['import_source']);
        $this->assertStringContainsString('32GB', $data['short_description']);

        $result = $this->import->evaluateRow($data);

        $this->assertSame('create', $result['action']);
        $this->assertSame(138.45, $result['cost_price']);
        $this->assertSame(200.0, $result['retail_price']);
    }

    public function test_skips_pinnacle_on_promo_root(): void
    {
        $data = $this->import->normalizeImportRow([
            'name' => 'Promo Bundle',
            'category_tree' => 'on-promo/specials',
            'images' => 'https://example.com/promo.jpg',
            'regular_price' => '100',
        ]);

        $result = $this->import->evaluateRow($data);

        $this->assertSame('skip', $result['action']);
        $this->assertSame('non_it', $result['reason']);
    }

    public function test_accepts_esquire_data_export_row(): void
    {
        config(['catalog.it_category_heads' => ['Cables & Adapters']]);

        $data = $this->import->normalizeImportRow([
            'name' => 'DC CONNECTOR MALE',
            'sku' => '="DCW"',
            'category_head' => 'Cables & Adapters ',
            'category' => 'Cable: Power',
            'images' => 'https://api.esquire.co.za/Resources/Images/Products/Big_images-(1).jfif.png',
            'regular_price' => '4.000045',
            'stock' => '106',
            'brand' => 'Securnix',
            'short_description' => 'DC Male Connector Cable',
        ]);

        $this->assertSame('DCW', $data['sku']);
        $this->assertSame('Peripherals & Accessories > Cables & Adapters', $data['categories']);

        $result = $this->import->evaluateRow($data);

        $this->assertSame('create', $result['action']);
        $this->assertSame(4.0, $result['cost_price']);
        $this->assertSame(6.08, $result['retail_price']);
    }

    public function test_skips_astrum_row_without_image(): void
    {
        $data = $this->import->normalizeImportRow([
            'sku' => 'AMP180GB',
            'name' => 'Mouse Pad with Rubber Base - MP180G (BLACK)',
            'regular_price' => '13',
            'srp_price' => '19',
            'stock' => '100',
            'category' => 'Cooling and Mousepad',
        ]);

        $this->assertSame('astrum', $data['import_source']);
        $this->assertSame('Astrum', $data['brand']);

        $result = $this->import->evaluateRow($data);

        $this->assertSame('skip', $result['action']);
        $this->assertSame('no_image', $result['reason']);
    }

    public function test_accepts_scoop_pricelist_row_with_image_and_markup(): void
    {
        $data = $this->import->normalizeImportRow([
            'sku' => 'ACB-ISP',
            'description' => 'Ubiquiti UISP airCube ISP WiFi Access Point',
            'cost_price' => '475',
            'list_price' => '650',
            'stock' => '331',
            'brand' => 'Ubiquiti',
            'images' => 'https://scoop.co.za/download/marketing/images/ACB-ISP.jpg',
        ]);

        $this->assertSame('scoop', $data['import_source']);
        $this->assertSame('Ubiquiti UISP airCube ISP WiFi Access Point', $data['name']);
        $this->assertSame('Ubiquiti', $data['brand']);
        $this->assertSame('Scoop', $data['supplier_name']);
        $this->assertSame('ACB-ISP', $data['supplier_sku']);
        $this->assertSame('https://scoop.co.za/download/marketing/images/ACB-ISP.jpg', $data['supplier_image_url']);
        $this->assertSame('Networking & Connectivity > Access Points', $data['categories']);

        $result = $this->import->evaluateRow($data);

        $this->assertSame('create', $result['action']);
        $this->assertSame(546.25, $result['cost_price']);
        $this->assertSame(650.0, $result['retail_price']);
    }

    public function test_scoop_replaces_distributor_brand_with_identifiable_oem(): void
    {
        $data = $this->import->normalizeImportRow([
            'sku' => 'POE-USBC',
            'description' => 'Procet PoE to USB-C 5V Power and Data Adapter',
            'cost_price' => '395',
            'stock' => '47',
            'brand' => 'Scoop',
            'images' => 'https://scoop.co.za/media/catalog/product/p/o/poe-usbc.jpg',
            'source_file' => 'scoop_pricelist.csv',
        ]);

        $this->assertSame('scoop', $data['import_source']);
        $this->assertSame('PROCET', $data['brand']);
        $this->assertSame('Scoop', $data['supplier_name']);
        $this->assertSame('POE-USBC', $data['supplier_sku']);
        $this->assertSame('https://scoop.co.za/media/catalog/product/p/o/poe-usbc.jpg', $data['supplier_image_url']);
        $this->assertSame(
            'https://scoop.co.za/procet-poe-to-usb-c-5v-power-and-data-adapter.html',
            $data['supplier_product_url']
        );
        $this->assertSame('Networking & Connectivity > POE Equipment', $data['categories']);

        $result = $this->import->evaluateRow($data);

        $this->assertSame('create', $result['action']);
        $this->assertSame(454.25, $result['cost_price']);
    }

    public function test_skips_scoop_row_without_image(): void
    {
        $data = $this->import->normalizeImportRow([
            'sku' => 'ACB-ISP',
            'description' => 'Ubiquiti UISP airCube ISP WiFi Access Point',
            'cost_price' => '475',
            'stock' => '331',
            'brand' => 'Ubiquiti',
            'images' => '',
        ]);

        $this->assertNotSame('scoop', $data['import_source'] ?? null);

        $data['import_source'] = 'scoop';
        $data['name'] = 'Ubiquiti UISP airCube ISP WiFi Access Point';

        $result = $this->import->evaluateRow($data);

        $this->assertSame('skip', $result['action']);
        $this->assertSame('no_image', $result['reason']);
    }

    public function test_scoop_import_skips_non_it_filters(): void
    {
        config(['catalog.excluded_product_terms' => ['torch', 'flashlight']]);

        $data = $this->import->normalizeImportRow([
            'sku' => 'LED-TORCH',
            'description' => 'Ubiquiti LED Torch Flashlight Accessory',
            'cost_price' => '99',
            'stock' => '10',
            'brand' => 'Ubiquiti',
            'images' => 'https://scoop.co.za/download/marketing/images/LED-TORCH.jpg',
        ]);

        $this->assertSame('scoop', $data['import_source']);

        $result = $this->import->evaluateRow($data);

        $this->assertSame('create', $result['action']);
    }

    public function test_products_table_has_supplier_cost_price_column(): void
    {
        $this->assertTrue(
            Schema::hasColumn('products', 'supplier_cost_price'),
            'products.supplier_cost_price must exist so imports can store supplier cost (ex-VAT)'
        );
    }

    public function test_import_persists_supplier_cost_price_beside_selling_price(): void
    {
        $product = Product::create([
            'name' => 'Ubiquiti UniFi Switch Lite 8 PoE',
            'slug' => 'ubiquiti-unifi-switch-lite-8-poe',
            'sku' => 'USW-Lite-8-PoE',
            'brand' => 'Ubiquiti',
            'price' => 2500,
            'cost_price' => 100,
            'is_active' => true,
            'in_stock' => true,
            'stock_quantity' => 5,
        ]);
        ProductImage::create([
            'product_id' => $product->id,
            'path' => 'products/usw-lite-8-poe.webp',
            'alt_text' => $product->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $row = [
            'name' => 'Ubiquiti UniFi Switch Lite 8 PoE',
            'sku' => 'USW-Lite-8-PoE',
            'brand' => 'Ubiquiti',
            'category_head' => 'Networking-Active',
            'categories' => 'Networking-Active > Switches',
            'regular_price' => '1800',
            'stock' => '5',
            'in_stock' => '1',
            'published' => '1',
            'images' => '',
            'supplier_name' => 'Scoop',
            'import_source' => 'scoop',
        ];

        $method = new \ReflectionMethod($this->import, 'importRow');
        $method->setAccessible(true);
        $status = $method->invoke($this->import, $row);

        $this->assertSame('updated', $status);

        $product->refresh();
        $this->assertSame(1800.0, (float) $product->supplier_cost_price);
        // Selling price must sit above the stored supplier cost (ex-VAT).
        $this->assertGreaterThan((float) $product->supplier_cost_price, (float) $product->price);
    }

    public function test_resolve_import_slug_avoids_soft_deleted_slug_collision(): void
    {
        $product = Product::create([
            'name' => 'Manhattan iPad 2 Silicon Slip',
            'slug' => 'manhattan-ipad-2-silicon-slip',
            'sku' => '450256',
            'price' => 150,
        ]);
        $product->delete();

        $method = new \ReflectionMethod($this->import, 'resolveImportSlug');
        $method->setAccessible(true);

        $slug = $method->invoke($this->import, 'Manhattan iPad 2 Silicon Slip', '450287', null);

        $this->assertSame('manhattan-ipad-2-silicon-slip-450287', $slug);
    }

    public function test_skips_row_without_sku(): void
    {
        $result = $this->import->evaluateRow([
            'name' => 'Network Switch',
            'category_head' => 'Networking-Active',
            'images' => 'https://example.com/switch.jpg',
            'regular_price' => '200',
            'brand' => 'Ubiquiti',
        ]);

        $this->assertSame('skip', $result['action']);
        $this->assertSame('no_sku', $result['reason']);
    }

    public function test_skips_row_without_brand(): void
    {
        $result = $this->import->evaluateRow([
            'name' => 'Network Switch',
            'sku' => 'USW-Lite-8',
            'category_head' => 'Networking-Active',
            'images' => 'https://example.com/switch.jpg',
            'regular_price' => '200',
        ]);

        $this->assertSame('skip', $result['action']);
        $this->assertSame('no_brand', $result['reason']);
    }

    public function test_skips_row_without_title(): void
    {
        $result = $this->import->evaluateRow([
            'name' => '',
            'sku' => 'USW-Lite-8',
            'brand' => 'Ubiquiti',
            'category_head' => 'Networking-Active',
            'images' => 'https://example.com/switch.jpg',
            'regular_price' => '200',
        ]);

        $this->assertSame('skip', $result['action']);
        $this->assertSame('no_title', $result['reason']);
    }
}
