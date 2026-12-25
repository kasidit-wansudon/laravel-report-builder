<?php

namespace OakStack\LaravelReportBuilder\Export;

use DateTimeInterface;
use OakStack\LaravelReportBuilder\Query\Day;
use OakStack\LaravelReportBuilder\Query\Decimal;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer as Xlsx;

/**
 * Streams to disk. After 1,048,576 lines, the most Excel can show, OpenSpout begins another sheet.
 */
final class ExcelWriter implements Writer
{
    private Xlsx $xlsx;

    /** @var array<string, Style> */
    private array $styles = [];

    public function open(string $path, string $title, array $headings): void
    {
        $this->xlsx = new Xlsx;
        $this->xlsx->openToFile($path);
        $this->line($headings, true);
    }

    public function line(array $values, bool $strong): void
    {
        $this->xlsx->addRow(new Row(array_map(fn ($value) => $this->cell($value, $strong), $values)));
    }

    public function close(): void
    {
        $this->xlsx->close();
    }

    /**
     * Cell::fromValue() would turn every text that begins with "=" into a formula, so the type is
     * always chosen here. An .xlsx knows text from formulas; it needs no apostrophe.
     */
    private function cell(mixed $value, bool $strong): Cell
    {
        // Excel calculates with 15 digits and would silently change the rest of an IMEI or card number.
        if ((is_int($value) || $value instanceof Decimal) && strlen(preg_replace('/\D/', '', (string) $value)) > 15) {
            $value = (string) $value;
        }

        return match (true) {
            $value === null, $value === '' => new Cell\EmptyCell(null, $this->style('', $strong)),
            is_bool($value) => new Cell\BooleanCell($value, $this->style('', $strong)),
            is_int($value), is_float($value) => new Cell\NumericCell($value, $this->style('', $strong)),
            $value instanceof Decimal => new Cell\NumericCell(
                $value->toFloat(),
                $this->style('#,##0'.($value->scale() ? '.'.str_repeat('0', $value->scale()) : ''), $strong),
            ),
            $value instanceof Day => new Cell\DateTimeCell($value->toDateTime(), $this->style('yyyy-mm-dd', $strong)),
            $value instanceof DateTimeInterface => new Cell\DateTimeCell($value, $this->style('yyyy-mm-dd hh:mm:ss', $strong)),
            default => new Cell\StringCell(mb_scrub((string) $value, 'UTF-8'), $this->style('', $strong)),
        };
    }

    private function style(string $format, bool $strong): Style
    {
        return $this->styles[$format.($strong ? '!' : '')] ??= $this->makeStyle($format, $strong);
    }

    private function makeStyle(string $format, bool $strong): Style
    {
        $style = new Style;

        // OpenSpout 4 (PHP 8.2 and 8.3) has setters, OpenSpout 5 returns copies.
        $old = method_exists($style, 'setFormat');

        if ($format !== '') {
            $style = $old ? $style->setFormat($format) : $style->withFormat($format);
        }

        if ($strong) {
            $style = $old ? $style->setFontBold() : $style->withFontBold(true);
        }

        return $style;
    }
}
