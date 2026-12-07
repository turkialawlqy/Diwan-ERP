<?php

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * Rows dated from one day to another, the last day included whatever the column holds (a date, or a date with
 * a time): from the first day up to, and not including, the day after the last. An index on the column is used.
 */
class DateRange
{
    /**
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public static function apply($query, string $column, Carbon $from, Carbon $to)
    {
        return $query->where($column, '>=', $from->toDateString())->where($column, '<', $to->copy()->addDay()->toDateString());
    }
}
