<?php

namespace OakStack\LaravelReportBuilder\Filters;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * Input: ['from' => '2026-01-01', 'to' => '2026-01-31'], both optional. The last day counts in full.
 */
final class DateRangeFilter extends Filter
{
    public static function make(string $column, ?string $label = null): self
    {
        return new self([$column], self::labelFor($column, $label));
    }

    public function apply(Builder $query, array $fields, mixed $value, string $timezone): void
    {
        [$from, $to] = array_map(
            fn (?string $day) => $day === null ? null : $this->day($day, $timezone),
            $this->pair($value, 'from', 'to'),
        );

        if ($from && $to && $from > $to) {
            throw $this->invalid('"from" is after "to".');
        }

        // Up to the start of the next day: "<= 23:59:59" would lose the last second.
        $to = $to?->addDay();

        // Days begin where the reader lives, the database keeps the time zone of the application.
        $sql = fn (Carbon $start) => $fields[0]->isDate()
            ? $start->format('Y-m-d')
            : $start->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');

        if ($from) {
            $query->whereRaw("{$fields[0]->sql} >= ?", [$sql($from)]);
        }

        if ($to) {
            $query->whereRaw("{$fields[0]->sql} < ?", [$sql($to)]);
        }
    }

    private function day(string $day, string $timezone): Carbon
    {
        // checkdate() because the parser would read 31 February as 3 March. MySQL begins with the year 1000.
        if (! preg_match('/^([1-9]\d{3})-(\d\d)-(\d\d)$/D', $day, $part) || ! checkdate((int) $part[2], (int) $part[3], (int) $part[1])) {
            throw $this->invalid("\"{$day}\" is not a date like 2026-01-31.");
        }

        return Carbon::parse($day, $timezone)->startOfDay();
    }
}
