<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\LazyCollection;

/**
 * 2026-12-02 elephant test: exports walked their list query with ->lazy(500), which pages with OFFSET. Each page
 * re-sorts (and re-counts, for withCount) the whole list, so an export got quadratically slower: 2,000 CRM contacts
 * took 1 s, 10,000 took 110 s.
 *
 * `$query->lazyInOrder(500)` instead reads the ordered ids once (same filters, same order, ids only), then loads the
 * rows 500 ids at a time (with the query's eager loads and counts) and yields them in that order. Linear, and the
 * file comes out in exactly the order of the screen list.
 */
final class LazyInOrder
{
    public static function register(): void
    {
        Builder::macro('lazyInOrder', function (int $chunkSize = 500): LazyCollection {
            /** @var Builder $this */
            $query = $this;
            $model = $query->getModel();
            $key = $model->getQualifiedKeyName();
            $ids = (clone $query)->setEagerLoads([])->toBase()->pluck($key)->all();

            return LazyCollection::make(function () use ($query, $key, $ids, $chunkSize, $model) {
                foreach (array_chunk($ids, $chunkSize) as $chunk) {
                    $rows = (clone $query)->whereIn($key, $chunk)->get()->keyBy($model->getKeyName());
                    foreach ($chunk as $id) {
                        if ($rows->has($id)) {
                            yield $rows->get($id);
                        }
                    }
                }
            });
        });
    }
}
