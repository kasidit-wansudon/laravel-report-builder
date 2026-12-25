<?php

namespace OakStack\LaravelReportBuilder\Query;

use DateTimeImmutable;
use JsonSerializable;

/**
 * A date without a time, which therefore has no time zone either.
 */
final class Day implements JsonSerializable
{
    public function __construct(private readonly string $date) {}

    public function toDateTime(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->date);
    }

    public function __toString(): string
    {
        return $this->date;
    }

    public function jsonSerialize(): string
    {
        return $this->date;
    }
}
