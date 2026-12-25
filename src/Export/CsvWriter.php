<?php

namespace OakStack\LaravelReportBuilder\Export;

use DateTimeInterface;
use RuntimeException;

final class CsvWriter implements Writer
{
    /** @var resource */
    private $file;

    public function open(string $path, string $title, array $headings): void
    {
        $this->file = fopen($path, 'wb');

        if (config('report-builder.csv_bom')) {
            fwrite($this->file, "\xEF\xBB\xBF");
        }

        $this->line($headings, true);
    }

    public function line(array $values, bool $strong): void
    {
        // The empty escape is not decoration: with PHP's default, a value ending in \" breaks out of its cell.
        if (fputcsv($this->file, array_map(self::cell(...), $values), escape: '', eol: "\r\n") === false) {
            throw new RuntimeException('The CSV file could not be written.');
        }
    }

    public function close(): void
    {
        if (! fflush($this->file) || ! fclose($this->file)) {
            throw new RuntimeException('The CSV file could not be written.');
        }
    }

    public static function cell(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? '1' : '0',
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_string($value) => self::harmless($value),
            default => (string) $value,   // numbers, which may well begin with a minus
        };
    }

    /**
     * A customer called =HYPERLINK("http://…") must not become a formula on the computer of the
     * accountant. The apostrophe tells spreadsheets that text follows.
     */
    private static function harmless(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $formula = preg_match('/^(?:[\t\r\n]|\s*[=+\-@＝＋－＠])/u', $text) && ! preg_match('/^-?\d+(\.\d+)?$/D', $text);

        return $formula ? "'".$text : $text;
    }
}
