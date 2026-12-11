<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Services\CatalogBrowseService;
use App\Services\CategoryMapperService;
use App\Services\ListingSpecFilterService;
use App\Services\SearchService;
use App\Services\SeoService;
use App\Support\StorefrontCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class ShopController extends Controller
{
    public function __construct(
        protected SearchService $search,
        protected SeoService $seo,
        protected CategoryMapperService $categoryMapper,
        protected CatalogBrowseService $browse,
        protected ListingSpecFilterService $specFilters,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        $searchTerm = trim((string) $request->get('q'));

        if ($categorySlug = trim((string) $request->get('category'), '/')) {
            $category = $this->categoryMapper->resolveCategoryForFilter($categorySlug);

            if ($category && $this->categoryMapper->isLegacyCategoryPath($categorySlug)) {
                $query = $request->except('category');
                $url = $category->url();

                if ($query !== []) {
                    $url .= '?'.http_build_query($query);
                }

                return redirect($url, 301);
            }
        }

        if ($searchTerm !== '') {
            $query = $this->search->productQuery($searchTerm);
            Product::applyStorefrontStockFilter($query, $request);
        } else {
            $query = Product::with(['category', 'images'])->where('is_active', true);
            Product::applyStorefrontStockFilter($query, $request);
        }

        $listingCategory = null;
        if ($categorySlug = $request->get('category')) {
            $listingCategory = $this->categoryMapper->resolveCategoryForFilter((string) $categorySlug);
            if ($listingCategory) {
                $query->whereIn('category_id', Category::descendantIds($listingCategory->id));
            }
        }

        $specFilters = $this->specFilters->filtersFor($listingCategory);
        $this->specFilters->apply($query, $request, $specFilters);

        if ($brand = $request->get('brand')) {
            $query->where('brand', $brand);
        }

        if ($request->boolean('deals')) {
            $query->where(function ($q) {
                $q->onSale();
                if (Schema::hasColumn('products', 'is_deal')) {
                    $q->orWhere('is_deal', true);
                }
            });
        }

        $now = now();
        if ($min = $request->get('price_min')) {
            $query->whereRaw(Product::effectivePriceSql().' >= ?', [$now, $now, (float) $min]);
        }

        if ($max = $request->get('price_max')) {
            $query->whereRaw(Product::effectivePriceSql().' <= ?', [$now, $now, (float) $max]);
        }

        $sort = $this->browse->requestedSort($request);
        $this->browse->applySort($query, $sort, $searchTerm !== '' ? $searchTerm : null);

        $products = $query->paginate(24)->withQueryString();
        $categories = StorefrontCache::remember(StorefrontCache::SHOP_CATEGORIES, function () {
            return Category::where('is_active', true)
                ->whereNull('parent_id')
                ->visibleInCatalog()
                ->with(['children' => fn ($q) => $q->where('is_active', true)->visibleInCatalog()->orderBy('sort_order')->with('parent')])
                ->orderBy('sort_order')
                ->get();
        });
        $brands = collect(StorefrontCache::remember(StorefrontCache::shopBrandsKey(), function () {
            return Product::query()
                ->where('is_active', true)
                ->whereNotNull('brand')
                ->where('brand', '!=', '')
                ->distinct()
                ->orderBy('brand')
                ->pluck('brand')
                ->all();
        }));

        $isParameterised = $request->hasAny([
            'q', 'category', 'brand', 'deals', 'price_min', 'price_max',
            'filter_brand', 'filter_cat', 'min_price', 'max_price',
            'cpu', 'ram', 'storage', 'screen',
        ])
            || ! $this->browse->isDefaultSort($request)
            || $products->currentPage() > 1;

        $paginationMeta = $isParameterised
            ? [
                'canonical' => seo_canonical_url(route('shop.index')),
                'prev' => $products->previousPageUrl(),
                'next' => $products->nextPageUrl(),
            ]
            : $this->seo->paginationMeta($products, route('shop.index'));

        $searchSuggestions = ($searchTerm !== '' && $products->isEmpty())
            ? $this->search->emptyState($searchTerm)
            : null;

        return view('shop.index', [
            'products' => $products,
            'categories' => $categories,
            'brands' => $brands,
            'specFilters' => $specFilters,
            'searchSuggestions' => $searchSuggestions,
            'showCategoryDirectory' => ! $isParameterised,
            'currentSort' => $sort,
            'paginationMeta' => $paginationMeta,
            'breadcrumbSchema' => $this->seo->breadcrumbSchema([
                ['name' => 'Home', 'url' => route('home')],
                ['name' => 'Shop', 'url' => route('shop.index')],
            ]),
            'collectionPageSchema' => $this->seo->collectionPageSchema(
                'Shop IT Products',
                route('shop.index'),
                'Browse laptops, desktops, networking, storage and software from Urban Focus.',
                $products,
            ),
        ]);
    }
}
