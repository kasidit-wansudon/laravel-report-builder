<?php

namespace OakStack\LaravelReportBuilder\Aggregates;

use OakStack\LaravelReportBuilder\Query\Field;

final class MinAggregate extends Aggregate
{
    public static function name(): string
    {
        return 'min';
    }

    public function overGroups(string $column): string
    {
        return "min(min({$column})) over ()";
    }

    public function value(mixed $raw, Field $field, string $timezone): mixed
    {
        return $field->value($raw, $timezone);   // a date stays a date
    }
}
