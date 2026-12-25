<?php

namespace OakStack\LaravelReportBuilder\Query;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use OakStack\LaravelReportBuilder\Exceptions\InvalidDefinition;
use OakStack\LaravelReportBuilder\ReportBuilder;

/**
 * Turns the report into SQL. The rows of the model and of every relation are subqueries, so their
 * global scopes (soft deletes, tenants) stay inside and no column name is ambiguous.
 *
 * Aliases: c0.. columns, g0.. group columns, s0.. aggregates of the group, t0.. aggregates of
 * everything, grp the number of the group.
 */
final class Compiler
{
    private const ROOT = 'report_rows';

    private readonly Model $model;

    private Builder $query;

    /** @var array<string, array{string, Model}> relation path => alias and model */
    private array $joined = [];

    /** @var array<string, Field> */
    private array $fields = [];

    public function __construct(EloquentBuilder $rows, private readonly ReportBuilder $report)
    {
        $this->model = $rows->getModel();
        $this->query = $this->model->getConnection()->query()->fromSub($rows, self::ROOT);
        $this->applyFilters();
    }

    /**
     * One record per line. The aggregates ride along as window functions: details, subtotals and
     * total come from one statement, so an order placed in the meantime cannot make them disagree.
     */
    public function details(): Builder
    {
        $query = $this->select($this->report->columnPaths(), 'c');
        $this->select($this->report->groups(), 'g');
        $groups = $this->sqlOf($this->report->groups());

        foreach ($this->report->aggregates() as $i => $aggregate) {
            $sql = $aggregate->sql($this->field($aggregate->column)->sql);
            $query->selectRaw("{$sql} over () as t{$i}");

            if ($groups) {
                $query->selectRaw("{$sql} over (partition by ".implode(', ', $groups).") as s{$i}");
            }
        }

        if ($groups) {
            $query->selectRaw('dense_rank() over (order by '.implode(', ', $groups).') as grp');
        }

        $orders = $this->report->orders();

        foreach ($this->report->groups() as $column) {
            $query->orderByRaw($this->field($column)->sql.' '.($orders[$column] ?? 'asc'));
        }

        foreach (array_diff_key($orders, array_flip($this->report->groups())) as $column => $direction) {
            $query->orderByRaw($this->field($column)->sql." {$direction}");
        }

        // Without a unique last criterion a row can be on two pages, and another one on none.
        return $query->orderByRaw($this->field($this->model->getKeyName())->sql);
    }

    /**
     * One group per line.
     */
    public function summary(): Builder
    {
        $query = $this->select($this->report->groups(), 'g');
        $groups = $this->sqlOf($this->report->groups());
        $query->groupByRaw(implode(', ', $groups));
        $keys = [];

        foreach ($this->report->aggregates() as $i => $aggregate) {
            $column = $this->field($aggregate->column)->sql;
            $query->selectRaw($aggregate->sql($column)." as s{$i}, ".$aggregate->overGroups($column)." as t{$i}");
            $keys[$aggregate->key()] = $aggregate->sql($column);
        }

        $orders = $this->report->orders();

        foreach ($orders as $key => $direction) {
            $query->orderByRaw(($keys[$key] ?? $this->field($key)->sql)." {$direction}");
        }

        foreach (array_diff($this->report->groups(), array_keys($orders)) as $column) {
            $query->orderByRaw($this->field($column)->sql);
        }

        return $query;
    }

    /**
     * How many lines there are, and the aggregates over all of them.
     */
    public function totals(): Builder
    {
        $query = $this->query->selectRaw('count(*) as n');

        foreach ($this->report->aggregates() as $i => $aggregate) {
            $query->selectRaw($aggregate->sql($this->field($aggregate->column)->sql)." as t{$i}");
        }

        return $query;
    }

    public function field(string $path): Field
    {
        return $this->fields[$path] ??= $this->resolve($path);
    }

    /** @param  list<string>  $columns */
    private function select(array $columns, string $alias): Builder
    {
        foreach ($columns as $i => $column) {
            $this->query->selectRaw($this->field($column)->sql." as {$alias}{$i}");
        }

        return $this->query;
    }

    /**
     * @param  list<string>  $columns
     * @return list<string>
     */
    private function sqlOf(array $columns): array
    {
        return array_map(fn (string $column) => $this->field($column)->sql, $columns);
    }

    private function applyFilters(): void
    {
        foreach ($this->report->activeFilters() as [$filter, $value]) {
            $filter->apply($this->query, array_map($this->field(...), $filter->columns), $value, $this->report->timezone());
        }
    }

    private function resolve(string $path): Field
    {
        if (! preg_match('/^[a-z_]\w*(\.[a-z_]\w*)*$/iD', $path)) {
            throw new InvalidDefinition("\"{$path}\" is not a column.");
        }

        $relations = explode('.', $path);
        $column = array_pop($relations);
        [$alias, $model] = $this->join($relations);

        return new Field($this->wrap("{$alias}.{$column}"), $model, $column);
    }

    /**
     * @param  list<string>  $relations
     * @return array{string, Model}
     */
    private function join(array $relations): array
    {
        if ($relations === []) {
            return [self::ROOT, $this->model];
        }

        $path = implode('.', $relations);

        if (isset($this->joined[$path])) {
            return $this->joined[$path];
        }

        $name = array_pop($relations);
        [$parentAlias, $parent] = $this->join($relations);
        $relation = method_exists($parent, $name) ? Relation::noConstraints(fn () => $parent->{$name}()) : null;

        // Through a "has many" every order would appear once per item, and its amount as often in the sum.
        if (! $relation instanceof BelongsTo || $relation instanceof MorphTo) {
            throw new InvalidDefinition("\"{$path}\" is not a belongsTo relation of ".$parent::class.'.');
        }

        $alias = 'rel_'.count($this->joined);
        $this->query->leftJoinSub(
            $relation->getQuery(),
            $alias,
            "{$alias}.{$relation->getOwnerKeyName()}",
            '=',
            "{$parentAlias}.{$relation->getForeignKeyName()}",
        );

        return $this->joined[$path] = [$alias, $relation->getRelated()];
    }

    private function wrap(string $name): string
    {
        return $this->query->getGrammar()->wrap($name);
    }
}
