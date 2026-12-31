<?php

namespace App\Support;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class SmartSearch
{
    public static function rank(iterable $items, string $query, callable $fields): Collection
    {
        $terms = preg_split('/\s+/', mb_strtolower(trim($query)), -1, PREG_SPLIT_NO_EMPTY);

        if (! $terms) {
            return collect($items)->values();
        }

        return collect($items)
            ->map(function ($item) use ($fields, $terms) {
                $haystack = mb_strtolower(implode(' ', array_map(fn ($v) => (string) $v, $fields($item))));
                $score = 0;
                foreach ($terms as $term) {
                    if (str_contains($haystack, $term)) {
                        $score += str_starts_with($haystack, $term) ? 2 : 1;
                    }
                }

                return ['item' => $item, 'score' => $score];
            })
            ->filter(fn ($row) => $row['score'] > 0)
            ->sortByDesc('score')
            ->pluck('item')
            ->values();
    }

    public static function paginate(Collection $items, int $perPage = 15): LengthAwarePaginator
    {
        $page = LengthAwarePaginator::resolveCurrentPage();
        $slice = $items->slice(($page - 1) * $perPage, $perPage)->values();

        return (new LengthAwarePaginator($slice, $items->count(), $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'query' => request()->query(),
        ]));
    }
}
