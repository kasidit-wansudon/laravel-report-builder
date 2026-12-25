<?php

namespace OakStack\LaravelReportBuilder\Query;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One column in the query, and how its raw database value becomes a number, a date or text.
 */
final class Field
{
    private readonly string $kind;

    private readonly int $scale;

    public function __construct(public readonly string $sql, Model $model, string $column)
    {
        $cast = $model->getCasts()[$column]
            ?? (in_array($column, $model->getDates(), true) ? 'datetime' : 'text');
        [$name, $parameter] = explode(':', strtolower($cast), 2) + [1 => ''];

        $this->kind = match ($name) {
            'int', 'integer', 'float', 'double', 'real' => 'number',
            'decimal' => 'decimal',
            'date', 'immutable_date' => 'date',
            'datetime', 'immutable_datetime', 'custom_datetime', 'timestamp' => 'datetime',
            'bool', 'boolean' => 'boolean',
            default => 'text',
        };
        $this->scale = (int) $parameter;
    }

    public function isDate(): bool
    {
        return $this->kind === 'date';
    }

    /**
     * Numbers come back as int, float or Decimal, dates as Carbon in the time zone of the report.
     */
    public function value(mixed $raw, string $timezone): mixed
    {
        return match (true) {
            $raw === null => null,
            $this->kind === 'number' => self::number($raw),
            $this->kind === 'decimal' => Decimal::of($raw, $this->scale),
            $this->kind === 'boolean' => (bool) $raw,
            $this->kind === 'date' => new Day(substr((string) $raw, 0, 10)),
            $this->kind === 'datetime' => (is_int($raw)
                ? Carbon::createFromTimestamp($raw)
                : Carbon::parse($raw, config('app.timezone')))->setTimezone($timezone),
            default => $raw,
        };
    }

    /**
     * Sums keep the scale of the column. Averages get two more digits.
     */
    public function total(mixed $raw, int $extraDigits = 0): int|float|Decimal|null
    {
        return match (true) {
            $raw === null => null,
            $this->kind === 'decimal' => Decimal::of($raw, $this->scale + $extraDigits),
            default => self::number($raw),
        };
    }

    public static function number(mixed $raw): int|float
    {
        // PostgreSQL and MySQL answer sum() and avg() as strings, SQLite as numbers.
        return is_string($raw) ? $raw + 0 : $raw;
    }
}
