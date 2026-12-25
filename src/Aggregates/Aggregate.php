<?php

namespace OakStack\LaravelReportBuilder\Aggregates;

use Illuminate\Support\Str;
use OakStack\LaravelReportBuilder\Query\Field;

abstract class Aggregate
{
    final protected function __construct(
        public readonly string $column,
        public readonly string $label,
    ) {}

    public static function make(string $column, ?string $label = null): static
    {
        return new static($column, $label ?? Str::headline(static::name().' '.str_replace('.', ' ', $column)));
    }

    /** The name for orderBy() and in the JSON, such as "sum_total_amount". */
    public function key(): string
    {
        return static::name().'_'.str_replace('.', '_', $this->column);
    }

    abstract public static function name(): string;

    public function sql(string $column): string
    {
        return static::name()."({$column})";
    }

    /**
     * The value over everything, computed in a query that is already grouped. That way groups and
     * total come from one statement and always add up.
     */
    abstract public function overGroups(string $column): string;

    public function value(mixed $raw, Field $field, string $timezone): mixed
    {
        return $field->total($raw);
    }
}
