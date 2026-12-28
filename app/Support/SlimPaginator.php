<?php

namespace App\Support;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Paginate a sorted list without making MySQL sort whole rows (2026-12-28).
 *
 * Tables like payments and platform_billing_payments store full gateway
 * responses in a JSON column. Sorting them with `select *` makes MySQL put
 * every matching row, JSON included, into its sort buffer, which failed
 * live with "1038 Out of sort memory". This sorts and paginates the ids
 * only (a tiny sort), then loads that page's full rows with the query's
 * own eager loads, in the same order.
 */
final class SlimPaginator
{
    public static function paginate(Builder $query, int $perPage, string $pageName = 'page'): LengthAwarePaginator
    {
        $model = $query->getModel();
        $keyName = $model->getKeyName();
        $qualifiedKey = $model->getQualifiedKeyName();

        $page = (clone $query)
            ->setEagerLoads([])
            ->select($qualifiedKey)
            ->paginate($perPage, ['*'], $pageName);

        $ids = collect($page->items())->pluck($keyName)->all();

        $rows = $ids === []
            ? collect()
            : $model->newQuery()
                ->with($query->getEagerLoads())
                ->whereIn($qualifiedKey, $ids)
                ->get()
                ->keyBy($keyName);

        $page->setCollection(collect($ids)->map(fn ($id) => $rows->get($id))->filter()->values());

        return $page;
    }
}
