<?php

namespace OakStack\LaravelReportBuilder\Aggregates;

use OakStack\LaravelReportBuilder\Query\Field;

final class AvgAggregate extends Aggregate
{
    public static function name(): string
    {
        return 'avg';
    }

    /** The average of the averages would be wrong: groups differ in size. */
    public function overGroups(string $column): string
    {
        return "sum(sum({$column})) over () * 1.0 / nullif(sum(count({$column})) over (), 0)";
    }

    public function value(mixed $raw, Field $field, string $timezone): mixed
    {
        return $field->total($raw, extraDigits: 2);
    }
}
