<?php

namespace OakStack\LaravelReportBuilder\Exceptions;

/**
 * A filter got a value it cannot use. Never ignored: a report over everything looks like an answer too.
 */
class InvalidInput extends ReportException
{
    public function __construct(public readonly string $filter, string $message)
    {
        parent::__construct($message);
    }

    /** The same shape as a validation error of Laravel, so a form can show it next to the field. */
    protected function body(): array
    {
        return ['message' => $this->getMessage(), 'errors' => ["filter.{$this->filter}" => [$this->getMessage()]]];
    }
}
