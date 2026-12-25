<?php

namespace OakStack\LaravelReportBuilder\Export;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Facades\Storage;
use OakStack\LaravelReportBuilder\ReportBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An export that runs, or ran, in the queue.
 *
 * @property string $id
 * @property string $status
 * @property string $format
 * @property int|null $row_count
 * @property string|null $error
 */
class ReportExport extends Model
{
    use HasUuids, Prunable;

    public const PENDING = 'pending';

    public const PROCESSING = 'processing';

    public const DONE = 'done';

    public const FAILED = 'failed';

    protected $guarded = [];

    protected $casts = ['row_count' => 'integer', 'completed_at' => 'datetime'];

    protected $visible = ['id', 'name', 'format', 'status', 'row_count', 'error', 'created_at', 'completed_at'];

    public static function start(ReportBuilder $report, string $format, Authenticatable $user, string $name, ?int $reportId = null): self
    {
        // Mistakes should be told now, not in the log of a worker or after a commit.
        Exporter::extension($format);
        $report->compile();
        serialize($report);

        $export = self::create([
            'report_id' => $reportId,
            'name' => $name,
            'format' => $format,
            'status' => self::PENDING,
            'requested_by' => (string) $user->getAuthIdentifier(),
            'disk' => config('report-builder.exports.disk'),
        ]);

        dispatch(new RunExport($export, $report, $user));

        return $export->refresh();
    }

    /** @param  Builder<self>  $query */
    public function scopeOwnedBy(Builder $query, Authenticatable $user): void
    {
        $query->where('requested_by', (string) $user->getAuthIdentifier());
    }

    public function path(): string
    {
        return trim(config('report-builder.exports.directory'), '/')."/{$this->id}.".Exporter::extension($this->format);
    }

    public function download(): StreamedResponse
    {
        return Storage::disk($this->disk)->download(
            $this->path(), $this->name.'.'.Exporter::extension($this->format), Exporter::headers($this->format),
        );
    }

    /** For "php artisan model:prune". */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(config('report-builder.exports.keep_days')));
    }

    protected function pruning(): void
    {
        Storage::disk($this->disk)->delete($this->path());
    }
}
