<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\CatalogBrowseService;
use App\Services\CategoryMapperService;
use App\Services\SeoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class BrandController extends Controller
{
    public function __construct(
        protected SeoService $seo,
        protected CategoryMapperService $categoryMapper,
        protected CatalogBrowseService $browse,
    ) {}

    public function index(): View
    {
        $brands = Schema::hasTable('brands')
            ? Brand::where('is_active', true)->orderBy('sort_order')->orderBy('name')->get()
            : collect();

        return view('brands.index', compact('brands'));
    }

    public function show(Request $request, Brand $brand): View
    {
        abort_unless($brand->is_active, 404);

        $brandSeo = config("brand_seo.{$brand->slug}", []);
        $pagination = null;

        $currentSort = $sort = $this->browse->requestedSort($request);
        $query = Product::with(['category', 'images'])
            ->where('is_active', true)
            ->withoutDuplicateListings()
            ->when(
                config('catalog.oos_always_visible', false),
                fn ($q) => $q->orderByRaw('CASE WHEN (manage_stock = 1 AND stock_quantity > 0) OR (manage_stock = 0 AND in_stock = 1) THEN 0 ELSE 1 END'),
                fn ($q) => $q->availableInStock()
            )
            ->where('brand', $brand->name);

        $this->browse->applySort($query, $sort);

        $products = $query->paginate(24)->withQueryString();

        $pagination = $this->seo->paginationMeta($products, route('brands.show', $brand));

        $featuredProducts = Product::with('images')
            ->where('is_active', true)
            ->availableInStock()
            ->where('brand', $brand->name)
            ->where('is_featured', true)
            ->latest()
            ->limit(4)
            ->get();

        if ($featuredProducts->isEmpty()) {
            $featuredProducts = $products->take(4);
        }

        $linkCategories = collect($brandSeo['links'] ?? [])
            ->map(function (array $link) {
                $path = $link['category_path'] ?? $link['category'] ?? null;

                if (! $path) {
                    return null;
                }

                return $this->categoryMapper->resolveCategoryForFilter($path);
            })
            ->filter()
            ->values();

        $faqs = $brandSeo['faqs'] ?? [];
        $faqSchema = $faqs !== [] ? $this->seo->faqSchema($faqs) : [];
        $brandSchema = $this->seo->brandSchema($brand);
        $relatedSolutions = $this->seo->solutionsForBrand($brand);

        $categories = Category::where('is_active', true)
            ->whereNull('parent_id')
            ->visibleInCatalog()
            ->with(['children' => fn ($q) => $q->where('is_active', true)->visibleInCatalog()->orderBy('sort_order')])
            ->orderBy('sort_order')
            ->get();

        return view('brands.show', compact(
            'brand',
            'brandSeo',
            'products',
            'featuredProducts',
            'linkCategories',
            'categories',
            'pagination',
            'currentSort',
            'faqs',
            'faqSchema',
            'brandSchema',
            'relatedSolutions',
        ));
    }
}
