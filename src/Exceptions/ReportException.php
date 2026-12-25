<?php

namespace OakStack\LaravelReportBuilder\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * The report cannot be made as it was asked for. The message is written for the person who asked.
 */
class ReportException extends RuntimeException
{
    /** Laravel calls this when nobody catches the exception; false leaves pages that want HTML alone. */
    public function render(Request $request): JsonResponse|false
    {
        return $request->expectsJson() ? response()->json($this->body(), 422) : false;
    }

    protected function body(): array
    {
        return ['message' => $this->getMessage()];
    }
}
