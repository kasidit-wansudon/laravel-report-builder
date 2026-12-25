<?php

namespace OakStack\LaravelReportBuilder\Aggregates;

use OakStack\LaravelReportBuilder\Query\Field;

/** Counts the rows in which the column has a value; use the key to count all of them. */
final class CountAggregate extends Aggregate
{
    public static function name(): string
    {
        return 'count';
    }

    public function overGroups(string $column): string
    {
        return "sum(count({$column})) over ()";
    }

    public function value(mixed $raw, Field $field, string $timezone): int
    {
        return (int) $raw;
    }
}
