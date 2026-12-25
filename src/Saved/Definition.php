<?php

namespace OakStack\LaravelReportBuilder\Saved;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use OakStack\LaravelReportBuilder\Aggregates;
use OakStack\LaravelReportBuilder\Exceptions\InvalidDefinition;
use OakStack\LaravelReportBuilder\Filters;
use OakStack\LaravelReportBuilder\ReportBuilder;
use OakStack\LaravelReportBuilder\ReportSource;

/**
 * Reads the JSON of a saved report. It is checked each time it is opened, not only when it is
 * saved: the source may have withdrawn a column since.
 */
final class Definition
{
    private const AGGREGATES = [
        'sum' => Aggregates\SumAggregate::class,
        'count' => Aggregates\CountAggregate::class,
        'avg' => Aggregates\AvgAggregate::class,
        'min' => Aggregates\MinAggregate::class,
        'max' => Aggregates\MaxAggregate::class,
    ];

    private const FILTERS = ['date_range', 'select', 'multi_select', 'search', 'number_range'];

    /** @return array<string, ReportSource> */
    public static function sourcesFor(Authenticatable $user): array
    {
        return array_filter(
            array_map(fn (string $class) => app($class), config('report-builder.sources')),
            fn (ReportSource $source) => $source->allows($user),
        );
    }

    public static function rules(): array
    {
        return [
            'columns' => ['array', 'list', 'max:40'],
            'columns.*' => ['string'],
            'filters' => ['array', 'list', 'max:20'],
            'filters.*' => ['array:type,column,columns,options,label'],
            'filters.*.type' => ['required', Rule::in(self::FILTERS)],
            'filters.*.column' => ['required_without:filters.*.columns', 'string'],
            'filters.*.columns' => ['array', 'list', 'min:1', 'max:5'],
            'filters.*.columns.*' => ['string'],
            'filters.*.options' => ['required_if:filters.*.type,select,multi_select', 'array', 'list', 'max:200'],
            'filters.*.options.*' => ['string', 'max:200'],
            'filters.*.label' => ['string', 'max:100'],
            'group_by' => ['array', 'list', 'max:5'],
            'group_by.*' => ['string'],
            'aggregates' => ['array', 'list', 'max:20'],
            'aggregates.*' => ['array:type,column,label'],
            'aggregates.*.type' => ['required', Rule::in(array_keys(self::AGGREGATES))],
            'aggregates.*.column' => ['required', 'string'],
            'aggregates.*.label' => ['string', 'max:100'],
            'order_by' => ['array', 'list', 'max:5'],
            'order_by.*' => ['array:key,direction'],
            'order_by.*.key' => ['required', 'string'],
            'order_by.*.direction' => [Rule::in(['asc', 'desc'])],
            'timezone' => ['timezone:all'],
            'input' => ['array'],
        ];
    }

    public static function build(string $source, array $definition, Authenticatable $viewer, array $input = []): ReportBuilder
    {
        $offered = (self::sourcesFor($viewer)[$source] ?? throw new InvalidDefinition("There is no source \"{$source}\"."));
        $headings = $offered->headings();
        $unknown = array_diff_key($definition, array_filter(self::rules(), fn (string $key) => ! str_contains($key, '.'), ARRAY_FILTER_USE_KEY));

        if ($unknown !== []) {
            throw new InvalidDefinition('Unknown part "'.array_key_first($unknown).'".');
        }

        $definition = Validator::validate($definition, self::rules());
        $report = ReportBuilder::source($offered::class, $viewer);

        // Every column passes here. What the source does not offer does not exist.
        $column = fn (string $path) => isset($headings[$path]) ? $path : throw new InvalidDefinition("There is no column \"{$path}\".");

        $report->columns(array_intersect_key(
            array_replace(array_flip(array_map($column, $definition['columns'] ?? [])), $headings),
            array_flip($definition['columns'] ?? []),
        ));

        foreach ($definition['filters'] ?? [] as $filter) {
            $report->filter(self::filter($filter, $column));
        }

        $report->groupBy(...array_map($column, $definition['group_by'] ?? []));

        foreach ($definition['aggregates'] ?? [] as $aggregate) {
            $report->aggregate(self::AGGREGATES[$aggregate['type']]::make($column($aggregate['column']), $aggregate['label'] ?? null));
        }

        $keys = array_map(fn (Aggregates\Aggregate $aggregate) => $aggregate->key(), $report->aggregates());

        foreach ($definition['order_by'] ?? [] as $order) {
            $report->orderBy(in_array($order['key'], $keys, true) ? $order['key'] : $column($order['key']), $order['direction'] ?? 'asc');
        }

        if (isset($definition['timezone'])) {
            $report->inTimezone($definition['timezone']);
        }

        return $report->input(array_replace($definition['input'] ?? [], $input));
    }

    private static function filter(array $filter, callable $column): Filters\Filter
    {
        $columns = array_map($column, $filter['columns'] ?? [$filter['column']]);
        $label = $filter['label'] ?? null;

        return match ($filter['type']) {
            'date_range' => Filters\DateRangeFilter::make($columns[0], $label),
            'select' => Filters\SelectFilter::make($columns[0], $filter['options'], $label),
            'multi_select' => Filters\MultiSelectFilter::make($columns[0], $filter['options'], $label),
            'search' => Filters\SearchFilter::make($columns, $label),
            'number_range' => Filters\NumberRangeFilter::make($columns[0], $label),
        };
    }
}
