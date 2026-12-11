<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class SearchService
{
    public function suggest(string $query, int $limit = 8): array
    {
        $query = trim($query);

        if (strlen($query) < 2) {
            return ['products' => [], 'brands' => [], 'categories' => []];
        }

        $products = $this->productQuery($query)->take($limit)->get();

        if ($products->isEmpty()) {
            $products = $this->productQuery($query, fuzzy: true)->take($limit)->get();
        }

        $brands = Product::where('is_active', true)
            ->whereNotNull('brand')
            ->where('brand', 'like', "%{$query}%")
            ->distinct()
            ->pluck('brand')
            ->take(4)
            ->map(fn ($name) => [
                'name' => $name,
                'url' => route('shop.index', ['brand' => $name]),
            ])
            ->values()
            ->all();

        if (Schema::hasTable('brands')) {
            $dbBrands = Brand::where('is_active', true)
                ->where('name', 'like', "%{$query}%")
                ->take(4)
                ->get()
                ->map(fn (Brand $b) => [
                    'name' => $b->name,
                    'url' => route('brands.show', $b),
                ]);
            $brands = collect($brands)->merge($dbBrands)->unique('name')->take(4)->values()->all();
        }

        $categories = Category::where('is_active', true)
            ->visibleInCatalog()
            ->where('name', 'like', "%{$query}%")
            ->orderBy('sort_order')
            ->take(4)
            ->get()
            ->map(fn (Category $c) => [
                'name' => $c->name,
                'url' => $c->url(),
            ])
            ->all();

        return [
            'products' => $products->map(fn (Product $p) => [
                'name' => $p->name,
                'url' => route('products.show', $p),
                'price' => 'R '.number_format($p->effective_price, 2),
                'brand' => $p->brand,
                'sku' => $p->sku,
                'image' => $p->display_image_url,
                'in_stock' => $p->isAvailable(),
            ])->all(),
            'brands' => $brands,
            'categories' => $categories,
        ];
    }

    public function productQuery(string $search, bool $fuzzy = false): Builder
    {
        $search = trim($search);

        $query = Product::with(['category', 'images'])
            ->where('is_active', true)
            ->withoutDuplicateListings()
            ->where(function (Builder $q) use ($search, $fuzzy) {
                if ($fuzzy) {
                    $this->applyFuzzySearch($q, $search);
                } else {
                    $this->applySearch($q, $search);
                }
            });

        if (config('catalog.hide_out_of_stock', true)) {
            if (config('catalog.list_eligible_out_of_stock', true)) {
                $query->availableOrListableOos();
            } else {
                $query->availableInStock();
            }
        }

        return $this->applyRelevanceOrder($query, $search);
    }

    /**
     * Categories and a few close matches for an empty search page.
     *
     * @return array{categories: Collection, products: Collection}
     */
    public function emptyState(string $search): array
    {
        $terms = $this->significantTerms($search);

        $matched = $terms === []
            ? collect()
            : Category::query()
                ->where('is_active', true)
                ->visibleInCatalog()
                ->where(function (Builder $q) use ($terms) {
                    foreach ($terms as $term) {
                        foreach ($this->termVariants($term) as $variant) {
                            $like = '%'.$variant.'%';
                            $q->orWhere('name', 'like', $like)->orWhere('slug', 'like', $like);
                        }
                    }
                })
                ->orderBy('sort_order')
                ->take(6)
                ->get();

        $categories = $matched->isNotEmpty()
            ? $matched
            : Category::query()
                ->where('is_active', true)
                ->visibleInCatalog()
                ->whereNull('parent_id')
                ->orderBy('sort_order')
                ->take(6)
                ->get();

        $products = $this->relaxedProducts($search, 4);
        if ($products->isEmpty()) {
            $products = $this->productQuery($search, fuzzy: true)->take(4)->get();
        }

        return [
            'categories' => $categories,
            'products' => $products,
        ];
    }

    public function relaxedProducts(string $search, int $limit = 4)
    {
        $terms = $this->significantTerms($search);
        if ($terms === []) {
            return collect();
        }

        $query = Product::with(['category', 'images'])
            ->where('is_active', true)
            ->withoutDuplicateListings()
            ->where(function (Builder $q) use ($terms) {
                foreach ($terms as $term) {
                    foreach ($this->termVariants($term) as $variant) {
                        $this->orWhereTermMatches($q, $variant);
                    }
                }
            });

        if (config('catalog.hide_out_of_stock', true)) {
            if (config('catalog.list_eligible_out_of_stock', true)) {
                $query->availableOrListableOos();
            } else {
                $query->availableInStock();
            }
        }

        return $this->applyRelevanceOrder($query, $search)->take($limit)->get();
    }

    public function applyRelevanceOrder(Builder $query, string $search): Builder
    {
        $search = trim($search);

        if ($search === '') {
            return $query;
        }

        $normalized = $this->normalizedCode($search);
        $lower = mb_strtolower($search);
        $prefix = $lower.'%';
        $contains = '%'.$lower.'%';
        $skuExpr = $this->normalizedCodeSql('sku');
        $mpnExpr = $this->normalizedCodeSql('model_number');

        $query->orderByRaw(Product::availabilityRankSql());

        $penalty = $this->accessoryPenaltySql($lower);
        $query->orderByRaw($penalty['sql'], $penalty['bindings']);

        $typeMatch = $this->typeMatchSql($search);
        $query->orderByRaw($typeMatch['sql'], $typeMatch['bindings']);

        $query->orderByRaw(
            "CASE
                WHEN LOWER(COALESCE(sku,'')) = ? THEN 0
                WHEN {$skuExpr} != '' AND {$skuExpr} = ? THEN 0
                WHEN LOWER(COALESCE(model_number,'')) = ? THEN 0
                WHEN {$mpnExpr} != '' AND {$mpnExpr} = ? THEN 0
                WHEN LOWER(COALESCE(sku,'')) LIKE ? THEN 1
                WHEN {$skuExpr} != '' AND {$skuExpr} LIKE ? THEN 1
                WHEN LOWER(COALESCE(model_number,'')) LIKE ? THEN 1
                WHEN LOWER(name) = ? THEN 2
                WHEN LOWER(name) LIKE ? THEN 3
                WHEN LOWER(name) LIKE ? THEN 4
                WHEN LOWER(COALESCE(brand,'')) LIKE ? THEN 5
                ELSE 8
            END",
            [
                $lower,
                $normalized,
                $lower,
                $normalized,
                $prefix,
                $normalized !== '' ? $normalized.'%' : $prefix,
                $prefix,
                $lower,
                $prefix,
                $contains,
                $prefix,
            ]
        )->orderByDesc('views');

        return $query;
    }

    public function applySearch(Builder $query, string $search): Builder
    {
        $terms = $this->significantTerms($search);

        foreach ($terms as $term) {
            $variants = $this->termVariants($term);
            $query->where(function (Builder $q) use ($variants) {
                foreach ($variants as $variant) {
                    $this->orWhereTermMatches($q, $variant);
                }
            });
        }

        return $query;
    }

    /**
     * @return list<string>
     */
    protected function significantTerms(string $search): array
    {
        $terms = preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($terms, fn ($term) => strlen($term) >= 2));
    }

    /**
     * @return list<string>
     */
    protected function termVariants(string $term): array
    {
        $term = mb_strtolower($term);
        $map = [
            'monitor' => ['monitor', 'monitors', 'display', 'screen'],
            'monitors' => ['monitor', 'monitors', 'display', 'screen'],
            'display' => ['display', 'monitor', 'screen'],
            'displays' => ['display', 'monitor', 'screen'],
            'screen' => ['screen', 'monitor', 'display'],
            'screens' => ['screen', 'monitor', 'display'],
            'laptop' => ['laptop', 'laptops', 'notebook', 'notebooks'],
            'laptops' => ['laptop', 'laptops', 'notebook', 'notebooks'],
            'notebook' => ['notebook', 'notebooks', 'laptop', 'laptops'],
            'notebooks' => ['notebook', 'notebooks', 'laptop', 'laptops'],
            'desktop' => ['desktop', 'desktops'],
            'desktops' => ['desktop', 'desktops'],
            'phone' => ['phone', 'phones', 'smartphone'],
            'phones' => ['phone', 'phones', 'smartphone'],
            'tablet' => ['tablet', 'tablets'],
            'tablets' => ['tablet', 'tablets'],
        ];

        return $map[$term] ?? [$term];
    }

    protected function orWhereTermMatches(Builder $query, string $term): void
    {
        $like = '%'.$term.'%';
        $normalized = $this->normalizedCode($term);

        $query->orWhere('name', 'like', $like)
            ->orWhere('sku', 'like', $like)
            ->orWhere('brand', 'like', $like)
            ->orWhere('model_number', 'like', $like)
            ->orWhere('short_description', 'like', $like)
            ->orWhere('barcode', 'like', $like)
            ->orWhere('specifications', 'like', $like)
            ->orWhereHas('category', function (Builder $c) use ($like) {
                $c->where('name', 'like', $like)
                    ->orWhere('slug', 'like', $like)
                    ->orWhereHas('parent', fn (Builder $p) => $p->where('name', 'like', $like)->orWhere('slug', 'like', $like));
            });

        if (strlen($normalized) >= 3) {
            $codeLike = '%'.$normalized.'%';
            $query->orWhereRaw($this->normalizedCodeSql('sku').' LIKE ?', [$codeLike])
                ->orWhereRaw($this->normalizedCodeSql('model_number').' LIKE ?', [$codeLike]);
        }
    }

    /**
     * @return array{sql: string, bindings: list<string>}
     */
    protected function accessoryPenaltySql(string $lowerQuery): array
    {
        $devices = ['laptop', 'laptops', 'notebook', 'notebooks', 'monitor', 'monitors', 'display', 'desktop', 'phone', 'tablet'];
        $isDeviceQuery = false;
        foreach ($devices as $device) {
            if (preg_match('/\b'.preg_quote($device, '/').'\b/u', $lowerQuery)) {
                $isDeviceQuery = true;
                break;
            }
        }

        if (! $isDeviceQuery) {
            return ['sql' => 'CASE WHEN 1 THEN 0 ELSE 0 END', 'bindings' => []];
        }

        $needles = ['charger', 'adapter', 'cable', 'dash cam', 'dashcam', 'sleeve', 'dock', 'power supply'];
        $parts = [];
        $bindings = [];
        foreach ($needles as $needle) {
            if (str_contains($lowerQuery, $needle)) {
                continue;
            }
            $parts[] = 'LOWER(name) LIKE ?';
            $bindings[] = '%'.$needle.'%';
        }

        if ($parts === []) {
            return ['sql' => 'CASE WHEN 1 THEN 0 ELSE 0 END', 'bindings' => []];
        }

        return [
            'sql' => 'CASE WHEN '.implode(' OR ', $parts).' THEN 1 ELSE 0 END',
            'bindings' => $bindings,
        ];
    }

    /**
     * Prefer rows whose name or category matches a device word in the query
     * (laptop, monitor) over rows that only matched a brand or a description.
     *
     * @return array{sql: string, bindings: list<string>}
     */
    protected function typeMatchSql(string $search): array
    {
        $variants = [];
        foreach ($this->significantTerms($search) as $term) {
            $lower = mb_strtolower($term);
            $expanded = $this->termVariants($lower);
            if ($expanded === [$lower] && ! in_array($lower, ['laptop', 'monitor', 'display', 'screen', 'notebook', 'desktop', 'phone', 'tablet'], true)) {
                continue;
            }
            if ($expanded === [$lower]) {
                continue;
            }
            foreach ($expanded as $variant) {
                $variants[$variant] = true;
            }
        }

        $variants = array_keys($variants);
        if ($variants === []) {
            return ['sql' => 'CASE WHEN 1 THEN 0 ELSE 0 END', 'bindings' => []];
        }

        $products = (new Product)->getTable();
        $categories = (new Category)->getTable();
        $nameParts = [];
        $categoryParts = [];
        $bindings = [];
        foreach ($variants as $variant) {
            $nameParts[] = 'LOWER('.$products.'.name) LIKE ?';
            $bindings[] = '%'.$variant.'%';
        }
        $categoryBindings = [];
        foreach ($variants as $variant) {
            $categoryParts[] = 'LOWER('.$categories.'.name) LIKE ?';
            $categoryBindings[] = '%'.$variant.'%';
            $categoryParts[] = 'LOWER('.$categories.'.slug) LIKE ?';
            $categoryBindings[] = '%'.$variant.'%';
        }

        $sql = 'CASE WHEN ('.implode(' OR ', $nameParts).' OR EXISTS (SELECT 1 FROM '.$categories.' WHERE '.$categories.'.id = '.$products.'.category_id AND ('.implode(' OR ', $categoryParts).'))) THEN 0 ELSE 1 END';

        return [
            'sql' => $sql,
            'bindings' => array_merge($bindings, $categoryBindings),
        ];
    }

    protected function normalizedCode(string $value): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $value));
    }

    protected function normalizedCodeSql(string $column): string
    {
        $safe = in_array($column, ['sku', 'model_number'], true) ? $column : 'sku';

        return "REPLACE(REPLACE(REPLACE(REPLACE(LOWER(COALESCE({$safe},'')), '-', ''), ' ', ''), '/', ''), '_', '')";
    }

    protected function applyFuzzySearch(Builder $query, string $search): void
    {
        $like = '%'.implode('%', str_split(preg_replace('/\s+/', '', $search))).'%';

        $query->where(function (Builder $q) use ($search, $like) {
            $q->where('name', 'like', "%{$search}%")
                ->orWhere('sku', 'like', "%{$search}%")
                ->orWhere('brand', 'like', "%{$search}%")
                ->orWhere('name', 'like', $like)
                ->orWhere('sku', 'like', $like);
        });
    }

    public function megaMenuCategories(): array
    {
        $columns = config('mega-menu.columns', []);
        $dbCategories = Category::where('is_active', true)
            ->whereNull('parent_id')
            ->visibleInCatalog()
            ->with(['children' => fn ($q) => $q->where('is_active', true)->visibleInCatalog()->orderBy('sort_order')])
            ->get()
            ->keyBy('slug');

        return collect($columns)->map(function ($col) use ($dbCategories) {
            $category = $dbCategories->get($col['slug']);

            return [
                'label' => $col['label'],
                'slug' => $col['slug'],
                'icon' => $col['icon'],
                'url' => $category
                    ? $category->url()
                    : route('shop.index', ['category' => $col['slug']]),
                'children' => $category?->children->map(fn ($c) => [
                    'name' => $c->name,
                    'url' => $c->url(),
                ])->all() ?? [],
            ];
        })->all();
    }
}
