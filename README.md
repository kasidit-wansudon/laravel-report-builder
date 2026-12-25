# laravel-report-builder

Describe a report over an Eloquent model once, then show it page by page, download it as CSV, Excel or
PDF, or let users save their own variants. Filters, groups, subtotals and exports all come from the same
description.

```php
use OakStack\LaravelReportBuilder\ReportBuilder;
use OakStack\LaravelReportBuilder\Aggregates\{CountAggregate, SumAggregate};
use OakStack\LaravelReportBuilder\Filters\{DateRangeFilter, SelectFilter};

$report = ReportBuilder::model(SalesOrder::class)
    ->columns(['so_number', 'customer.name' => 'Customer', 'total_amount', 'created_at'])
    ->filter(DateRangeFilter::make('created_at'))
    ->filter(SelectFilter::make('status', ['pending', 'shipped', 'delivered']))
    ->groupBy('status')
    ->aggregate(SumAggregate::make('total_amount', 'Total Revenue'))
    ->aggregate(CountAggregate::make('id', 'Order Count'))
    ->orderBy('total_amount', 'desc')
    ->inTimezone('Asia/Bangkok')
    ->input((array) $request->query('filter'));     // ?filter[status]=shipped&filter[created_at][from]=2026-01-01

return $report->paginate(50, $request->integer('page', 1));   // rows, groups and totals as JSON
return $report->export('excel', 'sales-march');               // a download
return $report->exportAsync('csv');                           // a queued job
```

The PDF of `php demo/quarter.php` begins like this:

```
Status     Order    Customer               Amount  Placed               Revenue   Average  Orders
delivered  SO-0032  Łódź Supplies          464.89  2026-02-16 06:00:00
delivered  SO-0044  Łódź Supplies          415.17  2026-03-06 06:00:00
…
delivered  Subtotal                                                     3473.35  231.5567      15
```

## Install

PHP 8.2+, Laravel 11.36+, 12 or 13, and a database with window functions: SQLite, PostgreSQL, MySQL 8 or
MariaDB 10.2. Not on Packagist, so Composer needs the address:

```bash
composer config repositories.reports vcs https://github.com/kasidit-wansudon/laravel-report-builder
composer require kasidit-wansudon/laravel-report-builder:dev-main
php artisan migrate                                             # for saved reports and queued exports
php artisan vendor:publish --tag=report-builder-config          # optional
```

To try it without an application: clone, `composer install`, `composer demo`. The files are in `demo/out`.

## How a report is put together

**Columns.** `customer.name` and `customer.region.name` follow `belongsTo` relations and respect their
scopes, so a soft-deleted customer stays hidden. Other relations are refused: through a `hasMany`, an order
with three items would be in the sum three times.

**Groups.** With `columns()` and `groupBy()` you get the records, sorted by group, with a subtotal for each.
Without `columns()` there is one line per group, which can be sorted by an aggregate:
`->orderBy('sum_total_amount', 'desc')`.

**Aggregates.** `Sum`, `Count`, `Avg`, `Min`, `Max`. They cover every row the filters let through, not only
the page. Rows, subtotals and total of an export are read in one statement and therefore add up even while
orders come in.

**Filters.** Declared once, answered through `input()`:

| Class | Input |
|---|---|
| `DateRangeFilter` | `['from' => '2026-01-01', 'to' => '2026-01-31']`, last day included |
| `SelectFilter` | one of the options |
| `MultiSelectFilter` | a list of options |
| `SearchFilter` | text, in one column or several: `make(['so_number', 'customer.name'])` |
| `NumberRangeFilter` | `['min' => 100, 'max' => 500]` |

Blank answers are skipped. Unknown filters and unusable values raise an exception (status 422 in an API),
because a report that quietly ignores a filter looks right and is wrong. `describe()` tells a front end which
input to draw.

**Types** come from the casts of the model. `decimal:2` keeps all digits of an amount; without a cast,
MySQL and PostgreSQL deliver decimals as text and Excel would get text. Dates are written, and days begin,
in the zone of `inTimezone()`; in JSON, times are UTC. Accessors and enum labels are not applied.

**Anything else** goes into `->constrain(fn ($query) => $query->whereNull('cancelled_at'))`.

## Exports

| | Lines | Good to know |
|---|---|---|
| `csv` | streamed | Text that a spreadsheet would run as a formula (`=`, `+`, `-`, `@` …) gets an apostrophe in front. That includes phone numbers like `+66…`. |
| `excel` | streamed, through [OpenSpout](https://github.com/openspout/openspout) | Text is stored as text, never as a formula. Numbers with more than 15 digits stay text, since Excel would round them. |
| `pdf` | at most 250, through [Dompdf](https://github.com/dompdf/dompdf) | Laid out in memory. The limit is in the config, the page is a Blade view: `vendor:publish --tag=report-builder-views`. |

Rows are read one at a time with all three databases; PostgreSQL and MySQL need special treatment for that,
which `src/Query/Cursor.php` takes care of. In the test suite 20,000 rows stay below 3 MB of extra memory.

`exportAsync()` returns a `ReportExport` whose `status` goes from `pending` over `processing` to `done` or
`failed`. The job runs as the user who asked, so global scopes that look at `auth()` work there too. Set
`retry_after` of your queue connection higher than `exports.timeout` in the config (600 seconds). Old files
go with `Schedule::command('model:prune', ['--model' => \OakStack\LaravelReportBuilder\Export\ReportExport::class])->daily()`.

## Saved reports over HTTP

Users can only save reports about sources you define. A source says which columns exist, who may use it and
which rows each reader sees:

```php
class SalesOrders extends ReportSource
{
    public function model(): string { return SalesOrder::class; }

    public function columns(): array { return ['so_number' => 'Order', 'customer.name' => 'Customer', 'total_amount', 'status']; }

    public function allows(Authenticatable $user): bool { return $user->can('see-sales'); }

    public function visible(Builder $query, Authenticatable $user): void { $query->where('branch_id', $user->branch_id); }
}

// config/report-builder.php
'sources' => ['sales_orders' => App\Reports\SalesOrders::class],
```

| Method | Path | |
|---|---|---|
| GET | `/api/reports` | own and published reports, and the sources with their columns |
| POST | `/api/reports` | save one; `is_public` publishes it |
| GET | `/api/reports/{slug}` | `?filter[…]=`, `?page=`, `?per_page=` (up to 200) |
| DELETE | `/api/reports/{slug}` | own ones |
| POST | `/api/reports/{slug}/export` | `{"format": "csv", "filter": {…}}`, answers 202 with an id |
| GET | `/api/reports/exports/{id}` | status |
| GET | `/api/reports/exports/{id}/download` | the file, for whoever asked for it |

```json
{
  "name": "Revenue by status",
  "source": "sales_orders",
  "definition": {
    "columns": ["so_number", "customer.name"],
    "filters": [{"type": "select", "column": "status", "options": ["pending", "shipped"]}],
    "group_by": ["status"],
    "aggregates": [{"type": "sum", "column": "total_amount", "label": "Revenue"}],
    "order_by": [{"key": "so_number", "direction": "desc"}],
    "timezone": "Asia/Bangkok",
    "input": {"status": "shipped"}
  }
}
```

A published report shares the definition, not the data: every reader gets the rows that `visible()` allows
them. Definitions are checked each time they are opened, so a column you withdraw is gone from old reports
too. The routes use the middleware `['web', 'auth']`, which is the login and the CSRF protection of your site.
For API tokens change that in the config to `['api', 'auth:sanctum']`.

## Limits

- No grouping by month or week, no relations to many, no formulas between columns.
- Subtotals make the database read all matching rows even for one page.
- Saved reports and exports remember their owner by id only, so all users have to come from one table.
- On SQLite, the search ignores case for A to Z only.
- In a callback given to `each()` you cannot query the same MySQL connection; it is still busy with the rows.
- The PDF font (DejaVu Sans) covers Latin, Greek and Cyrillic. Thai, Chinese or Arabic text needs another
  font in the published view.
- There is no user interface.

## Tests

```bash
composer install
composer test
```

SQLite in memory by default; one test is skipped there because SQLite stores decimals as floats. The suite
has also passed on PostgreSQL 14 and MySQL 9.6 (`TEST_DB=pgsql` or `mysql` plus Laravel's `DB_*` variables;
it empties that database), with Laravel 11.36, 11.57, 12.78 and 13.49 on PHP 8.4 and 8.5. MariaDB and PHP 8.2
and 8.3 have not been tried.

## License

[MIT](LICENSE)
