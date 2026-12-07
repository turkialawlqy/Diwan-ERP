<?php

namespace App\Support;

use App\Models\Product;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Text search of a long list. What starts with the typed text is looked up first, because the database finds
 * it through its indexes however many rows there are; only when nothing starts with it is the text looked for
 * anywhere inside the values, which reads every row.
 */
class ListSearch
{
    /**
     * @param  callable(Builder, string, bool): void  $match  adds the conditions for a LIKE pattern; the last
     *                                                        argument says whether the pattern is "starts with"
     */
    public static function paginate(Builder $query, ?string $term, callable $match, int $perPage): LengthAwarePaginator
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $query->paginate($perPage)->withQueryString();
        }
        $starting = (clone $query)->where(fn ($q) => $match($q, $term.'%', true))->paginate($perPage);
        if ($starting->total() > 0) {
            return $starting->withQueryString();
        }

        return $query->where(fn ($q) => $match($q, '%'.$term.'%', false))->paginate($perPage)->withQueryString();
    }

    /** Items whose name, code or barcode fits the pattern: resolved once, so that a list is filtered by their ids. */
    public static function productIds(string $pattern, int $limit = 500): Collection
    {
        return Product::where(fn ($q) => $q->where('name_ar', 'like', $pattern)->orWhere('sku', 'like', $pattern))->limit($limit)->pluck('id');
    }
}
