<?php

namespace OakStack\LaravelReportBuilder;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use OakStack\LaravelReportBuilder\Aggregates\Aggregate;
use OakStack\LaravelReportBuilder\Exceptions\InvalidDefinition;
use OakStack\LaravelReportBuilder\Exceptions\InvalidInput;
use OakStack\LaravelReportBuilder\Export\Exporter;
use OakStack\LaravelReportBuilder\Export\ReportExport;
use OakStack\LaravelReportBuilder\Filters\Filter;
use OakStack\LaravelReportBuilder\Query\Compiler;
use OakStack\LaravelReportBuilder\Query\Line;
use OakStack\LaravelReportBuilder\Query\Reader;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * With columns() a report lists records, and groupBy() adds a subtotal below each group. Without
 * columns() there is one line per group.
 */
class ReportBuilder
{
    /** @var array<string, string> path => heading */
    private array $columns = [];

    /** @var array<string, Filter> */
    private array $filters = [];

    /** @var list<string> */
    private array $groups = [];

    /** @var array<string, Aggregate> */
    private array $aggregates = [];

    /** @var array<string, string> */
    private array $orders = [];

    private array $input = [];

    private ?string $timezone = null;

    private ?Closure $constraint = null;

    private ?Authenticatable $viewer = null;

    /**
     * @param  class-string<Model>  $model
     * @param  class-string<ReportSource>|null  $source
     */
    private function __construct(private readonly string $model, private readonly ?string $source = null) {}

    /**
     * A report written in code. It sees every row that the global scopes of the model let through.
     *
     * @param  class-string<Model>  $model
     */
    public static function model(string $model): static
    {
        if (! is_subclass_of($model, Model::class)) {
            throw new InvalidArgumentException("{$model} is not an Eloquent model.");
        }

        return new static($model);
    }

    /**
     * A report about a source, limited to what this user may see.
     *
     * @param  class-string<ReportSource>  $source
     */
    public static function source(string $source, Authenticatable $viewer): static
    {
        return (new static(app($source)->model(), $source))->viewedBy($viewer);
    }

    public function viewedBy(Authenticatable $viewer): static
    {
        $this->viewer = $viewer;

        return $this;
    }

    /** @param  array<int|string, string>  $columns  paths such as "customer.name", or path => heading */
    public function columns(array $columns): static
    {
        $this->columns = self::headings($columns);

        return $this;
    }

    public function filter(Filter $filter): static
    {
        $this->filters[$filter->key()] = $filter;

        return $this;
    }

    /**
     * The answers to the filters, usually (array) $request->query('filter'). Empty ones do not count.
     */
    public function input(array $values): static
    {
        // Not just "if ($unknown)": the key of ?filter[]=x is 0.
        if (($unknown = array_key_first(array_diff_key($values, $this->filters))) !== null) {
            throw new InvalidInput((string) $unknown, "This report has no filter \"{$unknown}\".");
        }

        $this->input = array_filter(
            $values,
            fn ($value) => array_filter((array) $value, fn ($part) => $part !== null && $part !== '') !== [],
        );

        return $this;
    }

    public function groupBy(string ...$columns): static
    {
        $this->groups = array_values(array_unique([...$this->groups, ...$columns]));

        return $this;
    }

    public function aggregate(Aggregate $aggregate): static
    {
        $this->aggregates[$aggregate->key()] = $aggregate;

        return $this;
    }

    /** @param  string  $key  a column, or in a report without columns() the key of an aggregate */
    public function orderBy(string $key, string $direction = 'asc'): static
    {
        if (! in_array($direction = strtolower($direction), ['asc', 'desc'], true)) {
            throw new InvalidDefinition("\"{$direction}\" is not a direction.");
        }

        $this->orders[$key] = $direction;

        return $this;
    }

    /** Where the reader lives. Decides when a day begins and how times are written. */
    public function inTimezone(string $timezone): static
    {
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            throw new InvalidDefinition("\"{$timezone}\" is not a time zone.");
        }

        $this->timezone = $timezone;

        return $this;
    }

    /** @param  Closure(Builder): mixed  $constraint  any further condition; such a report cannot be queued */
    public function constrain(Closure $constraint): static
    {
        $this->constraint = $constraint;

        return $this;
    }

    // ---- results

    public function paginate(int $perPage = 50, int $page = 1): ReportPage
    {
        $perPage = max(1, $perPage);
        $page = max(1, min($page, intdiv(PHP_INT_MAX, $perPage)));   // beyond that the offset is no integer
        $reader = new Reader($this, $compiler = $this->compile());
        $query = $this->isDetailed() ? $compiler->details() : $compiler->summary();
        $records = (clone $query)->forPage($page, $perPage)->get();
        $totals = $this->compile()->totals()->first();

        return new ReportPage(
            headings: $this->allHeadings(),
            rows: $records->map(fn (object $row) => $reader->row($row)->values)->all(),
            groups: $this->isDetailed() && $this->groups
                ? $records->unique('grp')->map(fn (object $row) => $reader->group($row))->values()->all()
                : [],
            totals: $reader->total($totals),
            total: $this->isDetailed() ? $totals->n : (clone $query)->reorder()->getCountForPagination(),
            perPage: $perPage,
            page: $page,
        );
    }

    /**
     * Hands out every line without ever holding more than one of them.
     *
     * @param  callable(Line): void  $line
     */
    public function each(callable $line): void
    {
        $compiler = $this->compile();

        (new Reader($this, $compiler))->each($this->isDetailed() ? $compiler->details() : $compiler->summary(), $line);
    }

    /**
     * A download. The file is finished before the first byte goes out, so an error halfway is an
     * error page and not a short file that looks complete.
     *
     * @param  string  $format  csv, excel or pdf
     */
    public function export(string $format, string $name = 'report'): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'report');

        try {
            $this->writeTo($path, $format, $name);
        } catch (\Throwable $e) {
            @unlink($path);

            throw $e;
        }

        return response()
            ->download($path, Exporter::fileName($name, $format), Exporter::headers($format))
            ->deleteFileAfterSend();
    }

    /** Returns how many records the file has, not counting headings and totals. */
    public function writeTo(string $path, string $format, string $title = 'Report'): int
    {
        return (new Exporter)->write($this, $path, $format, $title);
    }

    /** Runs in the queue; the returned record tells when the file is ready. */
    public function exportAsync(string $format, ?Authenticatable $for = null, string $name = 'report'): ReportExport
    {
        return ReportExport::start($this, $format, $for ?? $this->viewer ?? auth()->user()
            ?? throw new LogicException('An export belongs to somebody: sign in or pass a user.'), $name);
    }

    // ---- for the query

    /** Checks the whole definition, including the relations, without running it. */
    public function compile(): Compiler
    {
        if ($this->columns === [] && $this->groups === []) {
            throw new InvalidDefinition('A report needs columns or groups.');
        }

        foreach (array_keys($this->orders) as $key) {
            if ($this->isDetailed() ? isset($this->aggregates[$key]) : ! in_array($key, [...$this->groups, ...array_keys($this->aggregates)], true)) {
                throw new InvalidDefinition("The lines of this report cannot be ordered by \"{$key}\".");
            }
        }

        $rows = $this->model::query();

        if ($this->source !== null) {
            $source = app($this->source);

            if ($this->viewer === null || ! $source->allows($this->viewer)) {
                throw new AuthorizationException('You may not see this report.');
            }

            $this->inBrackets($rows, fn () => $source->visible($rows, $this->viewer));
        }

        if ($this->constraint) {
            $this->inBrackets($rows, fn () => ($this->constraint)($rows));
        }

        return new Compiler($rows, $this);
    }

    /**
     * An orWhere() in constrain() must not let in what visible() has shut out, nor the other way round.
     * where(Closure) would do the same but forgets joins and withTrashed().
     */
    private function inBrackets(Builder $rows, Closure $conditions): void
    {
        $query = $rows->getQuery();
        $before = $query->wheres;
        $query->wheres = [];
        $conditions();

        if ($query->wheres !== []) {
            $nested = $query->forNestedWhere();
            $nested->wheres = $query->wheres;
            $before[] = ['type' => 'Nested', 'query' => $nested, 'boolean' => 'and'];
        }

        $query->wheres = $before;
    }

    /** Lets the database look at the query as well, without reading a row. */
    public function check(): static
    {
        $compiler = $this->compile();
        $query = $this->isDetailed() ? $compiler->details() : $compiler->summary();

        // The savepoint keeps an open transaction of the application alive when PostgreSQL says no.
        $query->getConnection()->transaction(fn () => $query->limit(0)->get());

        return $this;
    }

    public function isDetailed(): bool
    {
        return $this->columns !== [];
    }

    /**
     * The groups come first: a subtotal needs its name next to it.
     *
     * @return list<string>
     */
    public function columnPaths(): array
    {
        return $this->isDetailed() ? array_values(array_unique([...$this->groups, ...array_keys($this->columns)])) : [];
    }

    /** @return list<string> */
    public function groups(): array
    {
        return $this->groups;
    }

    /** @return list<Aggregate> */
    public function aggregates(): array
    {
        return array_values($this->aggregates);
    }

    /** @return array<string, string> */
    public function orders(): array
    {
        return $this->orders;
    }

    /** @return list<Filter> */
    public function filters(): array
    {
        return array_values($this->filters);
    }

    /** @return list<array{Filter, mixed}> */
    public function activeFilters(): array
    {
        return array_map(
            fn (string $key) => [$this->filters[$key], $this->input[$key]],
            array_keys($this->input),
        );
    }

    public function timezone(): string
    {
        return $this->timezone ?? config('app.timezone');
    }

    /** @return array<string, string> of the columns and the aggregates behind them */
    public function allHeadings(): array
    {
        $offered = $this->source ? app($this->source)->headings() : [];
        $headings = [];

        foreach ($this->isDetailed() ? $this->columnPaths() : $this->groups as $path) {
            $headings[$path] = $this->columns[$path] ?? $offered[$path] ?? self::heading($path);
        }

        foreach ($this->aggregates as $key => $aggregate) {
            $headings[$key] = $aggregate->label;
        }

        return $headings;
    }

    /** @param  array<int|string, string>  $columns */
    public static function headings(array $columns): array
    {
        $headings = [];

        foreach ($columns as $path => $heading) {
            is_int($path) ? $headings[$heading] = self::heading($heading) : $headings[$path] = $heading;
        }

        return $headings;
    }

    private static function heading(string $path): string
    {
        return Str::headline(str_replace('.', ' ', $path));
    }

    /**
     * The viewer is not part of the queued report: the job looks the user up again, as somebody may
     * have lost access since.
     */
    public function __serialize(): array
    {
        if ($this->constraint) {
            throw new LogicException('A report with constrain() cannot be queued. Use a global scope or a ReportSource.');
        }

        return array_diff_key(get_object_vars($this), ['viewer' => 1, 'constraint' => 1]);
    }

    public function __unserialize(array $data): void
    {
        foreach ($data as $property => $value) {
            $this->{$property} = $value;
        }
    }
}
