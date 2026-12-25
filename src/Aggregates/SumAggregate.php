<?php

namespace OakStack\LaravelReportBuilder\Aggregates;

final class SumAggregate extends Aggregate
{
    public static function name(): string
    {
        return 'sum';
    }

    public function overGroups(string $column): string
    {
        return "sum(sum({$column})) over ()";
    }
}
