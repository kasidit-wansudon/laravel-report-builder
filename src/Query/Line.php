<?php

namespace OakStack\LaravelReportBuilder\Query;

/**
 * One line of the finished report.
 */
final class Line
{
    public const ROW = 'row';

    public const SUBTOTAL = 'subtotal';

    public const TOTAL = 'total';

    /** @param  array<string, mixed>  $values  by column path or aggregate key */
    public function __construct(public readonly string $type, public readonly array $values) {}
}
