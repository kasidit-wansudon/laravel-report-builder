<?php

namespace OakStack\LaravelReportBuilder\Export;

use InvalidArgumentException;
use OakStack\LaravelReportBuilder\Query\Line;
use OakStack\LaravelReportBuilder\ReportBuilder;

final class Exporter
{
    /** format => extension, media type, writer */
    public const FORMATS = [
        'csv' => ['csv', 'text/csv; charset=UTF-8', CsvWriter::class],
        'excel' => ['xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', ExcelWriter::class],
        'pdf' => ['pdf', 'application/pdf', PdfWriter::class],
    ];

    public static function extension(string $format): string
    {
        return self::format($format)[0];
    }

    /** The name of the download. A slash in it, as in "Q1/2026", would be an error 500. */
    public static function fileName(string $name, string $format): string
    {
        return str_replace(['/', '\\'], '-', $name).'.'.self::extension($format);
    }

    /** @return array<string, string> */
    public static function headers(string $format): array
    {
        return ['Content-Type' => self::format($format)[1], 'X-Content-Type-Options' => 'nosniff'];
    }

    /** Returns the number of records or groups, without headings and totals. */
    public function write(ReportBuilder $report, string $path, string $format, string $title): int
    {
        $headings = $report->allHeadings();
        $keys = array_keys($headings);
        $firstPlainColumn = count($report->groups()) < count($report->columnPaths()) ? count($report->groups()) : null;
        $rows = 0;

        /** @var Writer $writer */
        $writer = new (self::format($format)[2]);
        $writer->open($path, $title, array_values($headings));

        $report->each(function (Line $line) use ($writer, $keys, $firstPlainColumn, &$rows) {
            $values = array_map(fn (string $key) => $line->values[$key] ?? null, $keys);

            match ($line->type) {
                Line::ROW => $rows++,
                Line::SUBTOTAL => $firstPlainColumn === null ?: $values[$firstPlainColumn] = __('Subtotal'),
                Line::TOTAL => $values[0] = __('Total'),
            };

            $writer->line($values, $line->type !== Line::ROW);
        });

        $writer->close();

        return $rows;
    }

    private static function format(string $format): array
    {
        return self::FORMATS[$format]
            ?? throw new InvalidArgumentException("Unknown format \"{$format}\", use ".implode(', ', array_keys(self::FORMATS)).'.');
    }
}
