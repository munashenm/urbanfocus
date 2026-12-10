<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class ListingSpecFilterService
{
    /**
     * Laptop listings can filter on spec keys the catalogue already stores.
     * Groups with no values are omitted.
     *
     * @return array<string, array{label: string, keys: list<string>, options: list<string>}>
     */
    public function filtersFor(?Category $category): array
    {
        if (! $category || ! $this->isLaptopListing($category)) {
            return [];
        }

        $rows = Product::query()
            ->whereIn('category_id', Category::descendantIds($category->id))
            ->where('is_active', true)
            ->whereNotNull('specifications')
            ->pluck('specifications');

        $filters = [];
        foreach ($this->groups() as $param => $group) {
            $counts = [];
            foreach ($rows as $specs) {
                if (! is_array($specs)) {
                    continue;
                }
                foreach ($group['keys'] as $key) {
                    $value = trim((string) ($specs[$key] ?? ''));
                    if ($value === '' || mb_strlen($value) > 80) {
                        continue;
                    }
                    $counts[$value] = ($counts[$value] ?? 0) + 1;
                    break;
                }
            }

            if ($counts === []) {
                continue;
            }

            arsort($counts);
            $filters[$param] = [
                'label' => $group['label'],
                'keys' => $group['keys'],
                'options' => array_slice(array_keys($counts), 0, 24),
            ];
        }

        return $filters;
    }

    /**
     * @param  array<string, array{label: string, keys: list<string>, options: list<string>}>  $filters
     */
    public function apply(Builder $query, Request $request, array $filters): void
    {
        foreach ($filters as $param => $group) {
            $value = trim((string) $request->query($param, ''));
            if ($value === '' || ! in_array($value, $group['options'], true)) {
                continue;
            }

            $query->where(function (Builder $q) use ($group, $value) {
                foreach ($group['keys'] as $key) {
                    $q->orWhere('specifications->'.$key, $value);
                }
            });
        }
    }

    public function isLaptopListing(Category $category): bool
    {
        $category->loadMissing('parent');
        $haystack = strtolower($category->slug.' '.$category->name.' '.($category->parent->slug ?? '').' '.($category->parent->name ?? ''));

        if (! preg_match('/laptop|notebook/', $haystack)) {
            return false;
        }

        $own = strtolower($category->slug.' '.$category->name);

        return preg_match('/bag|case|sleeve|charger|dock|mount/', $own) !== 1;
    }

    /**
     * @return array<string, array{label: string, keys: list<string>}>
     */
    protected function groups(): array
    {
        return [
            'cpu' => [
                'label' => 'CPU',
                'keys' => ['CPU', 'Processor', 'Chipset'],
            ],
            'ram' => [
                'label' => 'RAM',
                'keys' => ['RAM', 'Memory'],
            ],
            'storage' => [
                'label' => 'Storage',
                'keys' => ['Storage', 'SSD', 'Hard drive'],
            ],
            'screen' => [
                'label' => 'Screen size',
                'keys' => ['Screen size', 'Screen', 'Display', 'Display size'],
            ],
        ];
    }
}
