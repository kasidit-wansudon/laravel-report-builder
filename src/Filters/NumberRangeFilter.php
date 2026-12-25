<?php

namespace OakStack\LaravelReportBuilder\Filters;

use Illuminate\Database\Query\Builder;

/**
 * Input: ['min' => 100, 'max' => 500], both optional and both included.
 */
final class NumberRangeFilter extends Filter
{
    public static function make(string $column, ?string $label = null): self
    {
        return new self([$column], self::labelFor($column, $label));
    }

    public function apply(Builder $query, array $fields, mixed $value, string $timezone): void
    {
        [$min, $max] = $this->pair($value, 'min', 'max');

        foreach (array_filter([$min, $max], fn ($number) => $number !== null) as $number) {
            if (! preg_match('/^-?\d{1,20}(\.\d{1,10})?$/D', $number)) {
                throw $this->invalid("\"{$number}\" is not a number.");
            }
        }

        if ($min !== null && $max !== null && (float) $min > (float) $max) {
            throw $this->invalid('"min" is greater than "max".');
        }

        // Without the cast PostgreSQL insists that a limit for an integer column is an integer.
        if ($min !== null) {
            $query->whereRaw("{$fields[0]->sql} >= cast(? as decimal(30, 10))", [$min]);
        }

        if ($max !== null) {
            $query->whereRaw("{$fields[0]->sql} <= cast(? as decimal(30, 10))", [$max]);
        }
    }
}
