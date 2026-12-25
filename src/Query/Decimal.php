<?php

namespace OakStack\LaravelReportBuilder\Query;

use JsonSerializable;

/**
 * Money as the database wrote it. A float would turn 9007199254740993.10 into ...992.
 */
final class Decimal implements JsonSerializable
{
    private function __construct(private readonly string $digits) {}

    public static function of(string|int|float $raw, int $scale): self
    {
        if (is_float($raw)) {                                   // SQLite has no decimals
            return new self(number_format($raw, $scale, '.', ''));
        }

        [$whole, $fraction] = explode('.', (string) $raw, 2) + [1 => ''];

        // More digits than asked for only come from avg(), where rounding is what one wants.
        return strlen(rtrim($fraction, '0')) > $scale
            ? new self(number_format((float) $raw, $scale, '.', ''))
            : new self($scale > 0 ? $whole.'.'.str_pad(substr($fraction, 0, $scale), $scale, '0') : $whole);
    }

    public function toFloat(): float
    {
        return (float) $this->digits;
    }

    public function scale(): int
    {
        return strlen(strrchr($this->digits, '.') ?: '.') - 1;
    }

    public function __toString(): string
    {
        return $this->digits;
    }

    public function jsonSerialize(): string
    {
        return $this->digits;
    }
}
