<?php

namespace OakStack\LaravelReportBuilder\Tests;

use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use LogicException;
use OakStack\LaravelReportBuilder\Exceptions\InvalidDefinition;
use OakStack\LaravelReportBuilder\Export\ReportExport;
use OakStack\LaravelReportBuilder\Export\RunExport;
use OakStack\LaravelReportBuilder\Filters\SelectFilter;
use OakStack\LaravelReportBuilder\ReportBuilder;
use OakStack\LaravelReportBuilder\Tests\Shop\OrdersOfMyBranch;
use OakStack\LaravelReportBuilder\Tests\Shop\SalesOrder;

class AsyncExportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['report-builder.csv_bom' => false]);
    }

    public function test_an_export_waits_in_the_queue_and_ends_on_the_disk(): void
    {
        $this->order('SO-1', '1', 'pending');
        $this->order('SO-2', '2', 'shipped');

        $export = $this->orders()->filter(SelectFilter::make('status', ['shipped']))->input(['status' => 'shipped'])
            ->exportAsync('csv', $this->user(), 'Q1/2026');

        $this->assertSame('pending', $export->status);
        $this->work();
        $this->assertSame(['done', 1, null], array_values($export->refresh()->only('status', 'row_count', 'error')));
        $this->assertNotNull($export->completed_at);
        $this->assertSame("\"So Number\"\r\nSO-2\r\n", Storage::disk('local')->get($export->path()));
        $this->assertStringContainsString('filename=Q1-2026.csv', $export->download()->headers->get('Content-Disposition'));
    }

    public function test_the_worker_sees_what_the_owner_sees(): void
    {
        $this->order('SO-north', '1', more: ['branch' => 'north']);
        $this->order('SO-south', '1', more: ['branch' => 'south']);
        SalesOrder::addGlobalScope('branch', function ($query) {
            if (auth()->check()) {   // a popular pattern, and wide open on a worker
                $query->where('branch', auth()->user()->name);
            }
        });

        try {
            $export = $this->orders()->exportAsync('csv', $this->user('south'));
            $this->work();
        } finally {
            SalesOrder::clearBootedModels();
        }

        $this->assertSame("\"So Number\"\r\nSO-south\r\n", Storage::disk('local')->get($export->path()));
        $this->assertFalse(auth()->check(), 'The next job must not run as this user.');
    }

    public function test_with_the_sync_queue_the_signed_in_user_stays(): void
    {
        config(['queue.default' => 'sync']);
        $this->actingAs($admin = $this->user('admin'));

        $this->orders()->exportAsync('csv', $this->user('south'));

        $this->assertTrue($admin->is(auth()->user()));
    }

    public function test_access_that_was_taken_away_in_the_meantime_counts(): void
    {
        $user = $this->user('north');
        $export = ReportBuilder::source(OrdersOfMyBranch::class, $user)->columns(['so_number'])->exportAsync('csv');
        $user->forceFill(['name' => 'guest'])->save();

        $this->work();

        $this->assertSame(['failed', 'You may not see this report.'], array_values($export->refresh()->only('status', 'error')));
        Storage::disk('local')->assertMissing($export->path());
    }

    public function test_the_reason_of_a_failure_is_told_but_no_internals(): void
    {
        config(['report-builder.pdf_max_lines' => 1]);
        $this->order('SO-1', '1');
        $this->order('SO-2', '1');
        $tooLong = $this->orders()->exportAsync('pdf', $this->user());
        $broken = $this->orders()->orderBy('no_such_column')->exportAsync('csv', $this->user());
        $attempts = 0;
        Event::listen(JobProcessing::class, function () use (&$attempts) {
            $attempts++;
        });

        $this->work();

        $this->assertStringContainsString('too many for a PDF', $tooLong->refresh()->error);
        $this->assertSame(['failed', 'The export failed.'], array_values($broken->refresh()->only('status', 'error')));
        $this->assertStringContainsString('no_such_column', DB::table('failed_jobs')->latest('id')->value('exception'));
        $this->assertSame(2, $attempts, 'A second attempt would fail as well.');
    }

    public function test_a_disk_that_refuses_the_file_is_a_failure(): void
    {
        $export = $this->orders()->exportAsync('csv', $this->user());
        Storage::shouldReceive('disk->putFileAs')->andReturnUsing(function ($directory, $file) use (&$temporary) {
            $temporary = $file->getPathname();

            return false;
        });

        $this->work();

        $this->assertSame('failed', $export->refresh()->status);
        $this->assertFileDoesNotExist($temporary);
    }

    public function test_giving_up_does_not_undo_a_file_that_was_finished(): void
    {
        $user = $this->user();
        $export = $this->orders()->exportAsync('csv', $user);
        $job = new RunExport($export, $this->orders(), $user);

        $job->failed(new TimeoutExceededException);
        $this->assertSame('The export took too long.', $export->refresh()->error);

        $this->work();
        $job->failed(new TimeoutExceededException);
        $this->assertSame(['done', null], array_values($export->refresh()->only('status', 'error')));
    }

    public function test_no_worker_starts_before_the_transaction_is_through(): void
    {
        config(['queue.default' => 'sync']);

        $export = DB::transaction(function () {
            $export = $this->orders()->exportAsync('csv', $this->user());
            $this->assertSame('pending', $export->fresh()->status);

            return $export;
        });

        $this->assertSame('done', $export->fresh()->status);
    }

    public function test_mistakes_are_told_before_anything_is_queued(): void
    {
        foreach ([
            fn () => ReportBuilder::model(SalesOrder::class)->exportAsync('csv', $this->user()),
            fn () => $this->orders()->exportAsync('csv'),                                                    // for whom?
            fn () => $this->orders()->constrain(fn ($query) => $query)->exportAsync('csv', $this->user()),   // a closure
        ] as $mistake) {
            try {
                DB::transaction($mistake);
                $this->fail('This was accepted.');
            } catch (InvalidDefinition|LogicException) {
                $this->assertSame([0, 0], [DB::table('jobs')->count(), ReportExport::count()]);
            }
        }
    }

    public function test_old_files_are_pruned_together_with_their_record(): void
    {
        $user = $this->user();
        $old = $this->orders()->exportAsync('csv', $user);
        $this->work();
        $this->travel(7)->days();
        $new = $this->orders()->exportAsync('csv', $user);
        $this->work();
        $this->travel(1)->minutes();

        $this->artisan('model:prune', ['--model' => [ReportExport::class]])->assertSuccessful();

        $this->assertSame([$new->id], ReportExport::pluck('id')->all());
        Storage::disk('local')->assertMissing($old->path());
        Storage::disk('local')->assertExists($new->path());
    }

    private function orders(): ReportBuilder
    {
        return ReportBuilder::model(SalesOrder::class)->columns(['so_number']);
    }
}
