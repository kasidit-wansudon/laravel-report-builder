<?php

namespace OakStack\LaravelReportBuilder\Export;

interface Writer
{
    /** @param  list<string>  $headings */
    public function open(string $path, string $title, array $headings): void;

    /** @param  list<mixed>  $values  null, bool, int, float, string, Decimal, Day or a DateTime */
    public function line(array $values, bool $strong): void;

    public function close(): void;
}
