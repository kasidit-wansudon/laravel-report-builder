<?php

namespace OakStack\LaravelReportBuilder\Filters;

use Illuminate\Database\Query\Builder;

/**
 * Input: a list of options, any of which may match.
 */
final class MultiSelectFilter extends SelectFilter
{
    public function apply(Builder $query, array $fields, mixed $value, string $timezone): void
    {
        $values = array_map($this->option(...), array_values((array) $value));

        $query->whereRaw($fields[0]->sql.' in ('.implode(', ', array_fill(0, count($values), '?')).')', $values);
    }
}
