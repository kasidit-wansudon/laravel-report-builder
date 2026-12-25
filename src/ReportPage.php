<?php

namespace OakStack\LaravelReportBuilder;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;
use OakStack\LaravelReportBuilder\Query\Day;
use OakStack\LaravelReportBuilder\Query\Decimal;

/**
 * One page for the screen. Groups and totals count every row the filters let through, not only the
 * rows of this page.
 */
final class ReportPage implements Arrayable, JsonSerializable
{
    /**
     * @param  array<string, string>  $headings
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $groups  of the rows on this page
     * @param  array<string, int|float|Decimal|Day|null>  $totals
     */
    public function __construct(
        public readonly array $headings,
        public readonly array $rows,
        public readonly array $groups,
        public readonly array $totals,
        public readonly int $total,
        public readonly int $perPage,
        public readonly int $page,
    ) {}

    public function lastPage(): int
    {
        return max(1, (int) ceil($this->total / $this->perPage));
    }

    public function toArray(): array
    {
        return [
            'headings' => $this->headings,
            'rows' => $this->rows,
            'groups' => $this->groups,
            'totals' => (object) $this->totals,
            'meta' => [
                'total' => $this->total,
                'page' => $this->page,
                'per_page' => $this->perPage,
                'last_page' => $this->lastPage(),
            ],
        ];
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
