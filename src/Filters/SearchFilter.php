<?php

namespace OakStack\LaravelReportBuilder\Filters;

use Illuminate\Database\Query\Builder;

/**
 * Input: text that one of the columns contains, upper and lower case alike.
 */
final class SearchFilter extends Filter
{
    /** @param  string|list<string>  $columns */
    public static function make(string|array $columns, ?string $label = null): self
    {
        $columns = array_values((array) $columns);

        return new self($columns, self::labelFor($columns[0], $label));
    }

    public function apply(Builder $query, array $fields, mixed $value, string $timezone): void
    {
        if (! is_string($value) && ! is_int($value)) {
            throw $this->invalid('expected text.');
        }

        // The database lowers both sides. PHP knows more letters than SQLite, and would not find "Łódź".
        // "50%" means a percent sign and not "50 and anything". "!" escapes alike in every database.
        $pattern = '%'.preg_replace('/[!%_]/', '!$0', mb_scrub((string) $value, 'UTF-8')).'%';

        $query->where(function (Builder $query) use ($fields, $pattern) {
            foreach ($fields as $field) {
                $query->orWhereRaw("lower({$field->sql}) like lower(?) escape '!'", [$pattern]);
            }
        });
    }
}
