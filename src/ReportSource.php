<?php

namespace OakStack\LaravelReportBuilder;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What users may build reports about. A saved report comes from a browser, so it can only use what a
 * source offers, and each reader sees the rows that visible() leaves.
 */
abstract class ReportSource
{
    /** @return class-string<Model> */
    abstract public function model(): string;

    /** @return array<int|string, string> column paths, or path => heading */
    abstract public function columns(): array;

    abstract public function allows(Authenticatable $user): bool;

    abstract public function visible(Builder $query, Authenticatable $user): void;

    /** @return array<string, string> path => heading */
    final public function headings(): array
    {
        return ReportBuilder::headings($this->columns());
    }
}
