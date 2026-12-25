<?php

namespace OakStack\LaravelReportBuilder\Aggregates;

use OakStack\LaravelReportBuilder\Query\Field;

final class MaxAggregate extends Aggregate
{
    public static function name(): string
    {
        return 'max';
    }

    public function overGroups(string $column): string
    {
        return "max(max({$column})) over ()";
    }

    public function value(mixed $raw, Field $field, string $timezone): mixed
    {
        return $field->value($raw, $timezone);   // a date stays a date
    }
}
