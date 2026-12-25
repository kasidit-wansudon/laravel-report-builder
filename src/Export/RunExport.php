<?php

namespace OakStack\LaravelReportBuilder\Export;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\File;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use OakStack\LaravelReportBuilder\Exceptions\ReportException;
use OakStack\LaravelReportBuilder\ReportBuilder;
use RuntimeException;
use Throwable;

class RunExport implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    /** An export that failed fails again, and one that took too long would take as long again. */
    public int $tries = 1;

    public bool $failOnTimeout = true;

    public int $timeout;

    public function __construct(
        private readonly ReportExport $export,
        private readonly ReportBuilder $report,
        private readonly Authenticatable $user,
    ) {
        $this->timeout = config('report-builder.exports.timeout');
        $this->onConnection(config('report-builder.exports.connection'));
        $this->onQueue(config('report-builder.exports.queue'));
        $this->afterCommit();
    }

    public function handle(): void
    {
        $this->export->update(['status' => ReportExport::PROCESSING]);
        $file = tempnam(sys_get_temp_dir(), 'report');

        try {
            $rows = $this->asUser(fn () => $this->report->viewedBy($this->user)
                ->writeTo($file, $this->export->format, $this->export->name));

            $path = $this->export->path();

            if (! Storage::disk($this->export->disk)->putFileAs(dirname($path), new File($file), basename($path))) {
                throw new RuntimeException("The export could not be stored on the disk {$this->export->disk}.");
            }
        } finally {
            @unlink($file);
        }

        $this->export->update([
            'status' => ReportExport::DONE, 'row_count' => $rows, 'error' => null, 'completed_at' => now(),
        ]);
    }

    /**
     * Nobody is signed in on a worker. A global scope like "if (auth()->check()) only my branch"
     * would let everything through there, so the owner of the export is signed in meanwhile.
     */
    private function asUser(callable $work): int
    {
        $guard = Auth::guard();
        $before = $guard->hasUser() ? $guard->user() : null;
        $guard->setUser($this->user);

        try {
            return $work();
        } finally {
            $before ? $guard->setUser($before) : $guard->forgetUser();
        }
    }

    public function failed(?Throwable $e): void
    {
        // Another worker may have finished the job while this one was given up.
        ReportExport::whereKey($this->export->getKey())->where('status', '!=', ReportExport::DONE)->update([
            'status' => ReportExport::FAILED,
            'completed_at' => now(),
            'error' => match (true) {
                $e instanceof ReportException, $e instanceof AuthorizationException => $e->getMessage(),
                $e instanceof TimeoutExceededException => 'The export took too long.',
                default => 'The export failed.',   // the details, SQL and all, are in failed_jobs
            },
        ]);
    }
}
