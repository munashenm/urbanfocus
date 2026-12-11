<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\BlackFridaySpecialService;
use App\Services\CatalogDeduper;
use App\Services\CategoryMapperService;
use App\Services\HomepageProductRotation;
use App\Support\SafeCache;
use App\Support\StorefrontCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function index(): View
    {
        $limit = (int) config('homepage.row_limit', 8);
        $rotationSeconds = app(HomepageProductRotation::class)->rotationSeconds();
        $bucket = intdiv(time(), $rotationSeconds);

        [$popularProducts, $topSellers, $laptopProducts, $networkingProducts, $securityProducts, $specialistProducts, $featuredProducts] = $this->remember(
            'home.product_rows_v6.'.$bucket,
            fn () => $this->homepageProductRows($limit),
            (int) ceil($rotationSeconds / 60)
        );

        $categories = $this->remember('home.categories_v4', fn () => $this->homepageCategories());

        if ($featuredProducts->count() < 4) {
            $featuredProducts = collect();
        }

        $brands = $this->remember('home.brands_v3', fn () => $this->homepageFeaturedBrands());

        $banners = Schema::hasTable('banners')
            ? Banner::active('home')->take(4)->get()
            : collect();

        $featuredArticle = null;
        $articles = collect();
        if (Schema::hasTable('articles')) {
            if (Schema::hasColumn('articles', 'is_featured')) {
                $featuredArticle = Article::published()->where('is_featured', true)->latest('published_at')->first();
            }

            $latestQuery = Article::published();
            if (Schema::hasColumn('articles', 'category')) {
                $latestQuery->where('category', '!=', 'news');
            }
            $latestQuery->latest('published_at');
            if ($featuredArticle) {
                $latestQuery->where('id', '!=', $featuredArticle->id);
            }
            $articles = $latestQuery->take(3)->get();
        }

        $heroSlides = config('homepage.hero_slides', []);
        $categoryIcons = config('homepage.category_icons', []);
        $sectionBrands = $this->remember('home.section_brands', fn () => $this->sectionBrands());

        $blackFridayActive = StorefrontCache::remember(StorefrontCache::BLACK_FRIDAY_ACTIVE, function () {
            return Product::query()
                ->where('is_active', true)
                ->tap(fn ($query) => app(BlackFridaySpecialService::class)->constrainToSpecials($query))
                ->exists();
        }, 60);
        $blackFridayProducts = $this->blackFridaySpecials();

        return view('home', compact(
            'featuredProducts', 'popularProducts', 'topSellers', 'networkingProducts',
            'laptopProducts', 'securityProducts', 'specialistProducts', 'categories', 'brands', 'banners',
            'articles', 'featuredArticle', 'heroSlides', 'categoryIcons', 'sectionBrands', 'blackFridayActive',
            'blackFridayProducts'
        ));
    }

    /**
     * In-stock sale products for the homepage strip. Featured products are the
     * homepage hero picks, then the largest discount. Queried live so the
     * section disappears when the sale window closes.
     */
    protected function blackFridaySpecials(int $limit = 8): Collection
    {
        return Product::query()
            ->with(['images', 'category'])
            ->where('is_active', true)
            ->tap(fn ($query) => app(BlackFridaySpecialService::class)->constrainHomepage($query))
            ->withoutDuplicateListings()
            ->tap(fn ($query) => app(BlackFridaySpecialService::class)->orderPinnedFirst($query))
            ->orderByDesc('is_featured')
            ->orderByRaw('((price - sale_price) / NULLIF(price, 0)) DESC')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Build unique homepage rows of equal length. Category rows are filled
     * before Top Sellers so a laptop shown in Business Laptops is not also
     * consumed by an earlier overlapping query.
     *
     * @return list<Collection<int, Product>>
     */
    protected function homepageProductRows(int $limit): array
    {
        $popular = $this->popularSouthAfricaProducts($limit);
        $used = $popular->pluck('id')->all();

        $laptops = $this->categoryProducts(
            'computing-office/laptops',
            $limit,
            config('homepage.section_product_brands.laptops', []),
            $used
        );
        $used = array_merge($used, $laptops->pluck('id')->all());

        $networking = $this->networkingShowcaseProducts($limit, $used);
        $used = array_merge($used, $networking->pluck('id')->all());

        $security = $this->categoryProducts(
            'security-surveillance',
            $limit,
            config('homepage.section_product_brands.cctv', []),
            $used
        );
        $used = array_merge($used, $security->pluck('id')->all());

        $specialist = $this->categoryProducts('specialist-technology', $limit, [], $used);
        $used = array_merge($used, $specialist->pluck('id')->all());

        $topSellers = $this->topSellerProducts($limit, $used);
        $used = array_merge($used, $topSellers->pluck('id')->all());

        $featured = $this->curatedFeaturedProducts($limit, $used);

        return [$popular, $topSellers, $laptops, $networking, $security, $specialist, $featured];
    }

    /**
     * Featured row only when there is a real curated set from the live catalogue.
     * Sparse leftover "deal" flags should not become a one-product homepage section.
     */
    protected function curatedFeaturedProducts(int $limit, array $excludeIds = [])
    {
        $featured = Product::with('images')
            ->forStorefront()
            ->where('is_featured', true);
        $this->applyHomepageExclusions($featured);
        $this->applyExcludedIds($featured, $excludeIds);
        $featured = $this->takeHomepageProducts($featured->latest(), $limit);

        return $featured->count() >= 4 ? $featured : collect();
    }

    /**
     * Popular storefront brands with logos, in the order from homepage config.
     *
     * @return Collection<int, Brand>
     */
    protected function homepageFeaturedBrands(): Collection
    {
        $defaults = collect(config('partners.default_brands', []))->keyBy('slug');
        $slugs = config('homepage.featured_brand_slugs', []);
        if ($slugs === []) {
            $slugs = $defaults->keys()->all();
        }

        $existing = collect();
        if (Schema::hasTable('brands')) {
            $existing = Brand::query()
                ->where('is_active', true)
                ->whereIn('slug', $slugs)
                ->get()
                ->keyBy('slug');
        }

        return collect($slugs)
            ->map(function (string $slug) use ($existing, $defaults) {
                $fallback = $defaults->get($slug);
                $brand = $existing->get($slug);

                if (! $brand && is_array($fallback)) {
                    $brand = new Brand([
                        'name' => $fallback['name'],
                        'slug' => $slug,
                        'logo' => $fallback['logo'] ?? null,
                        'is_active' => true,
                    ]);
                }

                if (! $brand instanceof Brand) {
                    return null;
                }

                $this->applyBrandLogo($brand, is_array($fallback) ? $fallback : null);

                return $brand->logo ? $brand : null;
            })
            ->filter()
            ->values();
    }

    /**
     * @param  array<string, mixed>|null  $fallback
     */
    protected function applyBrandLogo(Brand $brand, ?array $fallback = null): void
    {
        if ($brand->logo) {
            return;
        }

        if (is_array($fallback) && ! empty($fallback['logo'])) {
            $brand->logo = $fallback['logo'];

            return;
        }

        $path = 'images/brands/'.$brand->slug.'.svg';
        if (is_file(public_path($path)) || is_file(base_path('public/'.$path))) {
            $brand->logo = $path;
        }
    }

    /** @return array<string, Collection<int, Brand>> */
    protected function sectionBrands(): array
    {
        $map = config('homepage.section_brands', []);
        $result = [];

        if (! Schema::hasTable('brands') || $map === []) {
            return $result;
        }

        $allSlugs = collect($map)->flatten()->unique()->values()->all();
        $bySlug = Brand::where('is_active', true)
            ->whereIn('slug', $allSlugs)
            ->get()
            ->keyBy('slug');

        $defaults = collect(config('partners.default_brands', []))->keyBy('slug');

        foreach ($map as $section => $slugs) {
            $result[$section] = collect($slugs)
                ->map(function (string $slug) use ($bySlug, $defaults) {
                    $brand = $bySlug->get($slug);
                    if (! $brand instanceof Brand) {
                        return null;
                    }
                    $this->applyBrandLogo($brand, $defaults->get($slug));

                    return $brand;
                })
                ->filter()
                ->values();
        }

        return $result;
    }

    /**
     * @param  list<string>  $preferredBrandSlugs
     * @param  list<int>  $excludeIds
     */
    protected function categoryProducts(string $slug, int $limit, array $preferredBrandSlugs = [], array $excludeIds = [])
    {
        $category = app(CategoryMapperService::class)->resolveCategoryForFilter($slug);
        if (! $category) {
            return collect();
        }

        $ids = Category::descendantIds($category->id);

        $base = Product::with('images')
            ->forStorefront()
            ->whereIn('category_id', $ids);

        $this->applyHomepageExclusions($base);
        $this->applyExcludedIds($base, $excludeIds);

        $selected = collect();

        if ($preferredBrandSlugs !== []) {
            $brandNames = $this->brandNamesForSlugs($preferredBrandSlugs);

            if ($brandNames !== []) {
                $selected = $this->takeHomepageProducts(
                    (clone $base)
                        ->whereIn(DB::raw('LOWER(TRIM(brand))'), $brandNames)
                        ->latest(),
                    $limit
                );
            }
        }

        if ($selected->count() < $limit) {
            $rest = $this->takeHomepageProducts(
                (clone $base)
                    ->when($selected->isNotEmpty(), fn ($q) => $q->whereNotIn('id', $selected->pluck('id')->all()))
                    ->latest(),
                $limit - $selected->count()
            );

            $selected = $selected->concat($rest);
        }

        return $selected->values();
    }

    protected function networkingShowcaseProducts(int $limit, array $excludeIds = [])
    {
        $config = config('homepage.networking_showcase', []);
        $brandSlugs = $config['brand_slugs'] ?? [];
        $brandNames = $this->brandNamesForSlugs($brandSlugs);

        if ($brandNames === []) {
            return $this->categoryProducts('networking-connectivity', $limit, [], $excludeIds);
        }

        $categoryIds = $this->categoryIdsForSlugs($config['category_slugs'] ?? []);
        if ($categoryIds === []) {
            $categoryIds = $this->categoryIdsForSlugs(['networking-connectivity']);
        }

        $query = Product::with('images')
            ->forStorefront()
            ->whereIn('category_id', $categoryIds)
            ->whereIn(DB::raw('LOWER(TRIM(brand))'), $brandNames);

        $this->applyHomepageExclusions($query);
        $this->applyExcludedIds($query, $excludeIds);
        $this->applyExcludedBrands($query, $config['exclude_brands'] ?? []);
        $this->applyExcludedNameTerms($query, $config['exclude_name_terms'] ?? []);

        $query->orderByRaw(
            "CASE
                WHEN LOWER(name) LIKE '%switch%' OR LOWER(name) LIKE '% crs%' OR LOWER(name) LIKE '%catalyst%' THEN 0
                WHEN LOWER(name) LIKE '%access point%' OR LOWER(name) LIKE '% u6-%' OR LOWER(name) LIKE '% u7-%' OR LOWER(name) LIKE '%unifi ap%' THEN 1
                WHEN LOWER(name) LIKE '%router%' OR LOWER(name) LIKE '%routerboard%' OR LOWER(name) LIKE '% hap%' OR LOWER(name) LIKE '%gateway%' THEN 2
                ELSE 3
            END"
        );

        $results = $this->takeHomepageProducts(
            $query->when(Schema::hasColumn('products', 'views'), fn ($q) => $q->orderByDesc('views'), fn ($q) => $q->latest()),
            $limit
        );

        if ($results->count() < $limit) {
            $fallback = $this->networkingShowcaseFallback($limit, $brandNames, $config, $excludeIds);
            $results = $this->mergeUniqueProducts($results, $fallback, $limit);
        }

        if ($results->count() < $limit) {
            $results = $this->mergeUniqueProducts(
                $results,
                $this->categoryProducts('networking-connectivity', $limit, [], $excludeIds),
                $limit
            );
        }

        return $results->values();
    }

    /** @param list<string> $brandNames @param array<string, mixed> $config @param list<int> $excludeIds */
    protected function networkingShowcaseFallback(int $limit, array $brandNames, array $config, array $excludeIds = [])
    {
        $categoryIds = $this->categoryIdsForSlugs(['networking-connectivity']);

        $query = Product::with('images')
            ->forStorefront()
            ->whereIn('category_id', $categoryIds)
            ->whereIn(DB::raw('LOWER(TRIM(brand))'), $brandNames);

        $this->applyHomepageExclusions($query);
        $this->applyExcludedIds($query, $excludeIds);
        $this->applyExcludedBrands($query, $config['exclude_brands'] ?? []);
        $this->applyExcludedNameTerms($query, $config['exclude_name_terms'] ?? []);

        $query->orderByRaw(
            "CASE
                WHEN LOWER(name) LIKE '%switch%' OR LOWER(name) LIKE '% crs%' OR LOWER(name) LIKE '%catalyst%' THEN 0
                WHEN LOWER(name) LIKE '%access point%' OR LOWER(name) LIKE '% u6-%' OR LOWER(name) LIKE '% u7-%' OR LOWER(name) LIKE '%unifi ap%' THEN 1
                WHEN LOWER(name) LIKE '%router%' OR LOWER(name) LIKE '%routerboard%' OR LOWER(name) LIKE '% hap%' OR LOWER(name) LIKE '%gateway%' THEN 2
                ELSE 3
            END"
        );

        return $this->takeHomepageProducts(
            $query->when(Schema::hasColumn('products', 'views'), fn ($q) => $q->orderByDesc('views'), fn ($q) => $q->latest()),
            $limit
        );
    }

    /**
     * @param  Collection<int, Product>  $primary
     * @param  Collection<int, Product>  $extra
     * @return Collection<int, Product>
     */
    protected function mergeUniqueProducts(Collection $primary, Collection $extra, int $limit): Collection
    {
        $seen = $primary->pluck('id')->flip();

        foreach ($extra as $product) {
            if ($primary->count() >= $limit) {
                break;
            }

            if ($seen->has($product->id)) {
                continue;
            }

            if (in_array($product->availabilityKey(), config('homepage.exclude_availability_keys', []), true)) {
                continue;
            }

            $seen->put($product->id, true);
            $primary->push($product);
        }

        return $primary->values();
    }

    /** @param list<string> $brands */
    protected function applyExcludedBrands($query, array $brands): void
    {
        foreach ($brands as $brand) {
            $brand = mb_strtolower(trim($brand));
            if ($brand !== '') {
                $query->whereRaw('LOWER(TRIM(brand)) != ?', [$brand]);
            }
        }
    }

    /** @param list<string> $terms */
    protected function applyExcludedNameTerms($query, array $terms): void
    {
        foreach ($terms as $term) {
            $term = trim($term);
            if ($term !== '') {
                $query->where('name', 'not like', '%'.$term.'%');
            }
        }
    }

    protected function applyHomepageExclusions($query): void
    {
        $this->applyExcludedNameTerms($query, config('homepage.exclude_name_terms', []));
        $this->applyExcludedAvailabilityKeys($query, config('homepage.exclude_availability_keys', []));
    }

    /** @param list<string> $keys */
    protected function applyExcludedAvailabilityKeys($query, array $keys): void
    {
        foreach ($keys as $key) {
            $key = trim($key);
            if ($key === '' || ! preg_match('/^[a-z0-9_]+$/', $key)) {
                continue;
            }

            $query->where(function ($q) use ($key) {
                $q->whereNull('specifications')
                    ->orWhere(function ($inner) use ($key) {
                        $qPattern = '%"Availability key":"'.$key.'"%';
                        $spaced = '%"Availability key": "'.$key.'"%';
                        $inner->where('specifications', 'not like', $qPattern)
                            ->where('specifications', 'not like', $spaced);
                    });
            });
        }
    }

    /**
     * Over-fetch then drop EU-stock (and similar) listings so homepage rows stay filled.
     *
     * @return Collection<int, Product>
     */
    protected function takeHomepageProducts($query, int $limit): Collection
    {
        if ($limit <= 0) {
            return collect();
        }

        return $this->rejectExcludedAvailability(
            app(HomepageProductRotation::class)->take($query, $limit * 4)
        )->take($limit)->values();
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return Collection<int, Product>
     */
    protected function rejectExcludedAvailability(Collection $products): Collection
    {
        $keys = config('homepage.exclude_availability_keys', []);

        if ($keys === []) {
            return $products;
        }

        return $products
            ->reject(fn (Product $product) => in_array($product->availabilityKey(), $keys, true))
            ->values();
    }

    /** @param list<int> $ids */
    protected function applyExcludedIds($query, array $ids): void
    {
        if ($ids !== []) {
            $query->whereNotIn('id', $ids);
        }
    }

    protected function applyPopularTypeOrder($query): void
    {
        $query->orderByRaw(
            "CASE
                WHEN LOWER(name) LIKE '%nitrokey%' OR LOWER(name) LIKE '%fido%' OR LOWER(name) LIKE '%pikvm%' THEN 0
                WHEN LOWER(name) LIKE '%switch%' OR LOWER(name) LIKE '%access point%' OR LOWER(name) LIKE '%unifi%' OR LOWER(name) LIKE '%router%' THEN 1
                WHEN LOWER(name) LIKE '%laptop%' OR LOWER(name) LIKE '%latitude%' OR LOWER(name) LIKE '%thinkpad%' OR LOWER(name) LIKE '%elitebook%' OR LOWER(name) LIKE '%notebook%' THEN 2
                WHEN (LOWER(name) LIKE '%camera%' OR LOWER(name) LIKE '% nvr%' OR LOWER(name) LIKE '%hikvision%' OR LOWER(name) LIKE '%dahua%') AND LOWER(name) NOT LIKE '%helmet%' THEN 3
                WHEN LOWER(name) LIKE '%nas%' OR LOWER(name) LIKE '%storage%' OR LOWER(name) LIKE '%ssd%' THEN 4
                ELSE 8
            END"
        );
    }

    /**
     * Mix products from the categories SA businesses buy most, instead of newest imports.
     */
    protected function popularSouthAfricaProducts(int $limit)
    {
        $perGroup = 2;
        $collected = collect();
        $paths = config('homepage.popular_category_paths', []);
        $laptopBrands = config('homepage.section_product_brands.laptops', []);
        $cctvBrands = config('homepage.section_product_brands.cctv', []);

        foreach ($paths as $path) {
            $preferred = match ($path) {
                'computing-office/laptops' => $laptopBrands,
                'security-surveillance' => $cctvBrands,
                default => [],
            };

            if ($path === 'networking-connectivity') {
                $batch = $this->networkingShowcaseProducts($perGroup);
                if ($batch->isEmpty()) {
                    $batch = $this->categoryProducts($path, $perGroup);
                }
            } else {
                $batch = $this->categoryProducts($path, $perGroup, $preferred);
            }

            $collected = $collected->concat($batch);
        }

        if ($collected->count() < $limit) {
            $fallback = Product::with('images')->forStorefront();
            $this->applyHomepageExclusions($fallback);

            if ($collected->isNotEmpty()) {
                $fallback->whereNotIn('id', $collected->pluck('id')->all());
            }

            $this->applyPopularTypeOrder($fallback);
            $fallback->when(Schema::hasColumn('products', 'views'), fn ($q) => $q->orderByDesc('views'), fn ($q) => $q->latest());

            $collected = $collected->concat($this->takeHomepageProducts($fallback, $limit));
        }

        return app(CatalogDeduper::class)->uniqueCollection($this->rejectExcludedAvailability($collected))->take($limit);
    }

    /**
     * Six core IT tiles for the homepage. Display labels come from config;
     * each tile still links to the canonical category URL.
     *
     * @return Collection<int, object{category: Category, label: string, blurb: string}>
     */
    protected function homepageCategories(): Collection
    {
        $mapper = app(CategoryMapperService::class);
        $tiles = collect();

        foreach (config('homepage.shop_by_category', []) as $tile) {
            $slug = (string) ($tile['slug'] ?? '');
            if ($slug === '') {
                continue;
            }

            $category = $mapper->resolveCategoryForFilter($slug);
            if (! $category || ! $category->is_active) {
                continue;
            }

            $tiles->push((object) [
                'category' => $category,
                'label' => (string) ($tile['label'] ?? $category->name),
                'blurb' => (string) ($tile['blurb'] ?? ''),
            ]);
        }

        return $tiles->values();
    }

    /** @param list<string> $slugs @return list<string> */
    protected function brandNamesForSlugs(array $slugs): array
    {
        if (! Schema::hasTable('brands')) {
            return [];
        }

        return Brand::where('is_active', true)
            ->whereIn('slug', $slugs)
            ->pluck('name')
            ->map(fn (string $name) => mb_strtolower(trim($name)))
            ->values()
            ->all();
    }

    protected function topSellerProducts(int $limit, array $excludeIds = [])
    {
        $brands = config('homepage.top_seller_brands', []);
        $categorySlugs = config('homepage.top_seller_categories', []);

        $query = Product::with('images')->forStorefront();
        $this->applyHomepageExclusions($query);
        $this->applyExcludedIds($query, $excludeIds);

        if ($brands !== []) {
            $normalized = array_map(fn (string $brand) => mb_strtolower(trim($brand)), $brands);
            $query->whereIn(DB::raw('LOWER(TRIM(brand))'), $normalized);
        }

        $categoryIds = $this->categoryIdsForSlugs($categorySlugs);
        if ($categoryIds !== []) {
            $query->whereIn('category_id', $categoryIds);
        }

        return $this->takeHomepageProducts(
            $query->when(Schema::hasColumn('products', 'views'), fn ($q) => $q->orderByDesc('views'), fn ($q) => $q->latest()),
            $limit
        );
    }

    /** @param list<string> $slugs */
    protected function categoryIdsForSlugs(array $slugs): array
    {
        $ids = [];

        $mapper = app(CategoryMapperService::class);

        foreach ($slugs as $slug) {
            $category = $mapper->resolveCategoryForFilter($slug);
            if ($category) {
                $ids = array_merge($ids, Category::descendantIds($category->id));
            }
        }

        return array_values(array_unique($ids));
    }

    protected function remember(string $key, callable $callback, int $minutes = 10): mixed
    {
        return SafeCache::remember($key, $minutes * 60, $callback, 'file');
    }
}
