<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\CategoryMapperService;
use App\Services\HomepageProductRotation;
use App\Support\CategoryTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class HomepageRotationTest extends TestCase
{
    use RefreshDatabase;

    public function test_rows_rotate_by_seed_keep_featured_first_and_skip_ineligible_products(): void
    {
        Cache::flush();
        app(CategoryMapperService::class)->ensureCanonicalTree();
        CategoryTree::forget();

        $computing = Category::query()->where('slug', 'computing-office')->whereNull('parent_id')->firstOrFail();
        $laptops = Category::query()->where('slug', 'laptops')->where('parent_id', $computing->id)->firstOrFail();

        $featured = [
            $this->laptop($laptops->id, 'Featured Latitude One', true),
            $this->laptop($laptops->id, 'Featured Latitude Two', true),
        ];
        foreach (range(1, 6) as $i) {
            $this->laptop($laptops->id, 'Rotating ProBook '.$i, false);
        }
        $this->laptop($laptops->id, 'No Picture Laptop', false, withImage: false);
        $this->laptop($laptops->id, 'Free Laptop', false, price: 0);
        $this->laptop($laptops->id, 'Out Of Stock Laptop', false, stock: 0);
        $this->laptop($laptops->id, 'Orderable Laptop', false, stock: 0, availability: 'available_on_order');

        $rotation = app(HomepageProductRotation::class);
        $query = Product::query()->where('category_id', $laptops->id)->where('is_active', true);

        $signatures = [];
        foreach (['alpha', 'beta', 'gamma', 'delta'] as $seed) {
            $picked = $rotation->take(clone $query, 4, $seed);
            $ids = $picked->pluck('id')->all();
            $this->assertCount(4, $ids);
            $this->assertSame(
                collect($featured)->sortBy('id')->pluck('id')->values()->all(),
                array_slice($ids, 0, 2)
            );
            $this->assertNotContains(
                Product::query()->where('name', 'No Picture Laptop')->value('id'),
                $ids
            );
            $this->assertNotContains(
                Product::query()->where('name', 'Free Laptop')->value('id'),
                $ids
            );
            $this->assertNotContains(
                Product::query()->where('name', 'Out Of Stock Laptop')->value('id'),
                $ids
            );
            $signatures[] = implode(',', array_slice($ids, 2));
        }

        $this->assertGreaterThan(1, count(array_unique($signatures)));

        $orderable = $rotation->take(clone $query, 20, 'orderable');
        $this->assertTrue($orderable->contains(fn (Product $product) => $product->name === 'Orderable Laptop'));
    }

    protected function laptop(
        int $categoryId,
        string $name,
        bool $featured,
        bool $withImage = true,
        float $price = 9000,
        int $stock = 4,
        ?string $availability = null,
    ): Product {
        $product = Product::factory()->create([
            'name' => $name,
            'category_id' => $categoryId,
            'brand' => 'Dell',
            'price' => $price,
            'is_featured' => $featured,
            'stock_quantity' => $stock,
            'manage_stock' => true,
            'in_stock' => $stock > 0,
            'specifications' => $availability ? ['Availability key' => $availability] : [],
        ]);

        if ($withImage) {
            ProductImage::query()->create([
                'product_id' => $product->id,
                'path' => 'products/laptop-'.$product->id.'.jpg',
                'is_primary' => true,
                'alt_text' => $product->name,
            ]);
        }

        return $product;
    }
}
