<?php

namespace OakStack\LaravelReportBuilder\Filters;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use OakStack\LaravelReportBuilder\Exceptions\InvalidInput;
use OakStack\LaravelReportBuilder\Query\Field;

/**
 * A question the report can be asked. It is declared once; the answer comes later through input().
 */
abstract class Filter
{
    /** @param  list<string>  $columns */
    protected function __construct(public readonly array $columns, public readonly string $label) {}

    /** The key in input() and in the query string. */
    public function key(): string
    {
        return $this->columns[0];
    }

    /**
     * @param  list<Field>  $fields  one for each column
     */
    abstract public function apply(Builder $query, array $fields, mixed $value, string $timezone): void;

    /**
     * What a form needs to draw the input.
     */
    public function describe(): array
    {
        return [
            'key' => $this->key(),
            'type' => Str::snake(Str::beforeLast(class_basename($this), 'Filter')),
            'label' => $this->label,
        ];
    }

    protected static function labelFor(string $column, ?string $label): string
    {
        return $label ?? Str::headline(str_replace('.', ' ', $column));
    }

    protected function invalid(string $message): InvalidInput
    {
        return new InvalidInput($this->key(), "{$this->label}: {$message}");
    }

    /**
     * Reads ['one' => ..., 'two' => ...] and nothing else.
     *
     * @return array{?string, ?string}
     */
    protected function pair(mixed $value, string $one, string $two): array
    {
        if (! is_array($value) || array_diff(array_keys($value), [$one, $two]) !== []) {
            throw $this->invalid("expected \"{$one}\" and \"{$two}\".");
        }

        return array_map(function (string $key) use ($value) {
            $part = $value[$key] ?? null;

            return match (true) {
                $part === null, $part === '' => null,
                is_scalar($part) && ! is_bool($part) => (string) $part,
                default => throw $this->invalid("\"{$key}\" is not a single value."),
            };
        }, [$one, $two]);
    }
}
