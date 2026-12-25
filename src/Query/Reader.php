<?php

namespace OakStack\LaravelReportBuilder\Query;

use Illuminate\Database\Query\Builder;
use OakStack\LaravelReportBuilder\ReportBuilder;

/**
 * Turns database rows into the lines of the report.
 */
final class Reader
{
    public function __construct(private readonly ReportBuilder $report, private readonly Compiler $compiler) {}

    /**
     * Every line in reading order: the rows of a group, its subtotal, and the total at the end.
     *
     * @param  callable(Line): void  $line
     */
    public function each(Builder $query, callable $line): void
    {
        $last = null;

        Cursor::each($query, function (object $row) use (&$last, $line) {
            if ($last !== null && isset($row->grp) && $row->grp !== $last->grp) {
                $this->subtotal($last, $line);
            }

            $line($this->row($row));
            $last = $row;
        });

        if ($last !== null) {
            if (isset($last->grp)) {
                $this->subtotal($last, $line);
            }

            if ($this->report->aggregates() !== []) {
                $line(new Line(Line::TOTAL, $this->total($last)));
            }
        }
    }

    public function row(object $row): Line
    {
        return new Line(Line::ROW, $this->report->isDetailed()
            ? $this->fields($row, $this->report->columnPaths(), 'c')
            : $this->group($row));
    }

    /** The columns of the group and its aggregates. */
    public function group(object $row): array
    {
        return $this->fields($row, $this->report->groups(), 'g') + $this->aggregates($row, 's');
    }

    public function total(object $row): array
    {
        return $this->aggregates($row, 't');
    }

    private function subtotal(object $row, callable $line): void
    {
        if ($this->report->aggregates() !== []) {
            $line(new Line(Line::SUBTOTAL, $this->group($row)));
        }
    }

    private function fields(object $row, array $columns, string $alias): array
    {
        $values = [];

        foreach ($columns as $i => $column) {
            $values[$column] = $this->compiler->field($column)->value($row->{$alias.$i}, $this->report->timezone());
        }

        return $values;
    }

    private function aggregates(object $row, string $alias): array
    {
        $values = [];

        foreach ($this->report->aggregates() as $i => $aggregate) {
            $values[$aggregate->key()] = $aggregate->value(
                $row->{$alias.$i}, $this->compiler->field($aggregate->column), $this->report->timezone(),
            );
        }

        return $values;
    }
}
