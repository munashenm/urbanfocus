<?php

namespace App\Services;

use App\Models\Product;
use App\Support\SafeCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Picks a varied homepage row from a cached list of eligible product IDs.
 * The list is shuffled in PHP with a time-bucket seed so shared hosting
 * never runs ORDER BY RAND() across the catalogue.
 */
class HomepageProductRotation
{
    public function take(Builder $query, int $limit, ?string $seed = null): Collection
    {
        if ($limit <= 0) {
            return collect();
        }

        $poolQuery = clone $query;
        $poolQuery->reorder();
        $this->constrainEligible($poolQuery);

        $sql = $poolQuery->toSql();
        $bindings = $poolQuery->getBindings();
        $poolKey = 'home.rotate.pool.'.md5($sql.'|'.json_encode($bindings));

        $pool = SafeCache::remember($poolKey, 1800, function () use ($poolQuery) {
            return $poolQuery->get(['id', 'is_featured'])
                ->map(fn (Product $product) => [
                    'id' => (int) $product->id,
                    'featured' => (bool) $product->is_featured,
                ])
                ->all();
        });

        if ($pool === []) {
            return collect();
        }

        $bucket = intdiv(time(), $this->rotationSeconds());
        $chosen = $this->choose($pool, $limit, $seed ?? ($poolKey.'|'.$bucket));

        if ($chosen === []) {
            return collect();
        }

        $products = Product::with('images')
            ->whereIn('id', $chosen)
            ->get()
            ->keyBy('id');

        return collect($chosen)
            ->map(fn (int $id) => $products->get($id))
            ->filter()
            ->values();
    }

    /**
     * Active, priced, pictured, and in stock or available on order.
     */
    public function constrainEligible(Builder $query): void
    {
        $query->where('price', '>', 0);
        $query->where(function (Builder $available) {
            $available->where(function (Builder $tracked) {
                $tracked->where('manage_stock', true)->where('stock_quantity', '>', 0);
            })->orWhere(function (Builder $untracked) {
                $untracked->where('manage_stock', false)->where('in_stock', true);
            })->orWhere(function (Builder $orderable) {
                foreach (['available_on_order', 'in_stock_za'] as $key) {
                    $orderable->orWhere('specifications', 'like', '%"Availability key":"'.$key.'"%')
                        ->orWhere('specifications', 'like', '%"Availability key": "'.$key.'"%');
                }
            });
        });
        $query->whereHas('images', function (Builder $images) {
            $images->where(function (Builder $path) {
                foreach (['placeholder', 'coming-soon', 'no-image', 'noimage', 'default-product', 'missing-image'] as $needle) {
                    $path->where('path', 'not like', '%'.$needle.'%');
                }
            });
        });
    }

    /**
     * Featured rows lead. When every candidate is featured, the window itself rotates.
     *
     * @param  list<array{id: int, featured: bool}>  $pool
     * @return list<int>
     */
    public function choose(array $pool, int $limit, string $seed): array
    {
        $pinned = [];
        $rest = [];
        foreach ($pool as $row) {
            if (! empty($row['featured'])) {
                $pinned[] = (int) $row['id'];
            } else {
                $rest[] = (int) $row['id'];
            }
        }

        sort($pinned);

        if ($rest === []) {
            $this->seededShuffle($pinned, $seed);

            return array_slice($pinned, 0, $limit);
        }

        $this->seededShuffle($rest, $seed);

        return array_slice(array_merge($pinned, $rest), 0, $limit);
    }

    public function rotationSeconds(): int
    {
        return max(60, (int) config('homepage.rotation_seconds', 600));
    }

    /**
     * @param  list<int>  $items
     */
    protected function seededShuffle(array &$items, string $seed): void
    {
        $count = count($items);
        if ($count < 2) {
            return;
        }

        mt_srand(crc32($seed));
        for ($i = $count - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
        }
        mt_srand();
    }
}
