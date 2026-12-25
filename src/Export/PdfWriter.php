<?php

namespace OakStack\LaravelReportBuilder\Export;

use Dompdf\Dompdf;
use OakStack\LaravelReportBuilder\Exceptions\ReportException;
use OakStack\LaravelReportBuilder\Query\Decimal;

/**
 * Renders resources/views/pdf.blade.php, which can be published and changed.
 */
final class PdfWriter implements Writer
{
    private string $path;

    private array $page;

    private array $lines = [];

    /** @var array<int, true> columns whose heading goes to the right as well */
    private array $numeric = [];

    public function open(string $path, string $title, array $headings): void
    {
        $this->path = $path;
        $this->page = ['title' => $title, 'headings' => $headings];
    }

    public function line(array $values, bool $strong): void
    {
        if (count($this->lines) >= $max = config('report-builder.pdf_max_lines')) {
            throw new ReportException("This report has more than {$max} lines, too many for a PDF. Use csv or excel, or narrow the filters.");
        }

        $cells = [];

        foreach ($values as $i => $value) {
            if ($number = is_int($value) || is_float($value) || $value instanceof Decimal) {
                $this->numeric[$i] = true;
            }

            $cells[] = ['text' => is_string($value) ? mb_scrub($value, 'UTF-8') : CsvWriter::cell($value), 'number' => $number];
        }

        $this->lines[] = ['strong' => $strong, 'cells' => $cells];
    }

    public function close(): void
    {
        // Dompdf loads nothing from the network and runs no scripts unless somebody switches it on.
        $pdf = new Dompdf(['defaultPaperOrientation' => 'landscape', 'defaultFont' => 'DejaVu Sans']);
        $pdf->loadHtml(view('report-builder::pdf', $this->page + [
            'lines' => $this->lines,
            'numeric' => $this->numeric,
        ])->render(), 'UTF-8');
        $pdf->render();

        file_put_contents($this->path, $pdf->output());
    }
}
