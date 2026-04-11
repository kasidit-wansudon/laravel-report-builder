# laravel-report-builder

Dynamic report builder for Laravel. Fluent API for filters, grouping, aggregation, and multi-format export (CSV, Excel, PDF).

[![Laravel](https://img.shields.io/badge/Laravel-11-red)](https://laravel.com)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

## Features

- Fluent builder API wrapping Eloquent/Query Builder
- Filter types: date range, select, multi-select, search
- Aggregation: sum, count, avg, max, min, custom
- Group by: single or multi-column
- Export: CSV, Excel (xlsx via Maatwebsite), PDF (via DomPDF)
- Async export for large datasets via queue
- Saved report definitions

## Quick Start

```php
$report = ReportBuilder::model(SalesOrder::class)
    ->columns(['so_number', 'customer.name', 'total_amount', 'status', 'created_at'])
    ->filter(DateRangeFilter::make('created_at'))
    ->filter(SelectFilter::make('status', ['pending','shipped','delivered']))
    ->groupBy('status')
    ->aggregate(SumAggregate::make('total_amount', 'Total Revenue'))
    ->aggregate(CountAggregate::make('id', 'Order Count'))
    ->orderBy('total_amount', 'desc')
    ->paginate(50);

// Export
return $report->export('excel');
return $report->export('csv');
return $report->exportAsync('pdf'); // via queue
```

## Database Schema

```sql
CREATE TABLE saved_reports (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(200) NOT NULL,
    slug            VARCHAR(200) NOT NULL UNIQUE,
    model_class     VARCHAR(255) NOT NULL,
    definition      JSON         NOT NULL,
    created_by      INT UNSIGNED NOT NULL,
    is_public       TINYINT(1)   NOT NULL DEFAULT 0,
    created_at      DATETIME,
    updated_at      DATETIME
) ENGINE=InnoDB;

CREATE TABLE report_exports (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    report_id       INT UNSIGNED,
    format          ENUM('csv','excel','pdf') NOT NULL,
    file_path       VARCHAR(500),
    status          ENUM('pending','processing','done','failed') NOT NULL DEFAULT 'pending',
    row_count       INT,
    error           TEXT,
    requested_by    INT UNSIGNED NOT NULL,
    created_at      DATETIME,
    completed_at    DATETIME,
    FOREIGN KEY (report_id) REFERENCES saved_reports(id)
) ENGINE=InnoDB;
```

## API Reference

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/reports` | List saved reports |
| POST | `/api/reports` | Save report definition |
| GET | `/api/reports/{slug}` | Get report data |
| POST | `/api/reports/{slug}/export` | Start export (returns job ID) |
| GET | `/api/reports/exports/{id}` | Check export status |
| GET | `/api/reports/exports/{id}/download` | Download exported file |

## Available Filters

| Filter Class | Input Type | Example |
|-------------|------------|---------|
| `DateRangeFilter` | Date picker range | Created between |
| `SelectFilter` | Dropdown | Status = shipped |
| `MultiSelectFilter` | Multi checkbox | Status in [pending, shipped] |
| `SearchFilter` | Text input | Customer name contains |
| `NumberRangeFilter` | Min/max input | Amount between 100-500 |

## Related Projects

- [laravel-wms-core](https://github.com/kasidit-wansudon/laravel-wms-core)
- [ai-report-gen](https://github.com/kasidit-wansudon/ai-report-gen)

## License

MIT
