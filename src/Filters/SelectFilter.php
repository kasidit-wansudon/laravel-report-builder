<?php

namespace OakStack\LaravelReportBuilder\Filters;

use Illuminate\Database\Query\Builder;

/**
 * Input: one of the options.
 */
class SelectFilter extends Filter
{
    /** @var array<int|string, string> value => label */
    protected array $options = [];

    /**
     * @param  array  $options  a list of values, or value => label
     */
    public static function make(string $column, array $options, ?string $label = null): static
    {
        $filter = new static([$column], self::labelFor($column, $label));
        $filter->options = array_is_list($options) ? array_combine($options, $options) : $options;

        return $filter;
    }

    public function apply(Builder $query, array $fields, mixed $value, string $timezone): void
    {
        $query->whereRaw("{$fields[0]->sql} = ?", [$this->option($value)]);
    }

    public function describe(): array
    {
        return parent::describe() + ['options' => array_map(
            fn ($value, $label) => ['value' => $value, 'label' => $label],
            array_keys($this->options),
            $this->options,
        )];
    }

    protected function option(mixed $value): string|int
    {
        if (! (is_string($value) || is_int($value)) || ! array_key_exists($value, $this->options)) {
            throw $this->invalid('this is not one of the options.');
        }

        return $value;
    }
}
