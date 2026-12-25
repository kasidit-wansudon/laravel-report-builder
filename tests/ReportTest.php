<?php

namespace OakStack\LaravelReportBuilder\Tests;

use OakStack\LaravelReportBuilder\Aggregates\AvgAggregate;
use OakStack\LaravelReportBuilder\Aggregates\CountAggregate;
use OakStack\LaravelReportBuilder\Aggregates\MaxAggregate;
use OakStack\LaravelReportBuilder\Aggregates\MinAggregate;
use OakStack\LaravelReportBuilder\Aggregates\SumAggregate;
use OakStack\LaravelReportBuilder\Exceptions\InvalidDefinition;
use OakStack\LaravelReportBuilder\Query\Line;
use OakStack\LaravelReportBuilder\ReportBuilder;
use OakStack\LaravelReportBuilder\Tests\Shop\Region;
use OakStack\LaravelReportBuilder\Tests\Shop\SalesOrder;
use PHPUnit\Framework\Attributes\DataProvider;

class ReportTest extends TestCase
{
    public function test_a_list_with_groups_subtotals_and_a_total(): void
    {
        $this->order('SO-1', '10.10', 'shipped');
        $this->order('SO-2', '0.20', 'pending');
        $this->order('SO-3', '20.20', 'shipped');
        $this->order('SO-4', '0.10', 'pending');

        $page = $this->byStatus()->orderBy('total_amount', 'desc')->paginate(3)->toArray();

        $this->assertSame(['status' => 'Status', 'so_number' => 'So Number', 'total_amount' => 'Total Amount',
            'sum_total_amount' => 'Total Revenue', 'count_id' => 'Order Count'], $page['headings']);
        $this->assertSame(['SO-2', 'SO-4', 'SO-3'], array_column($page['rows'], 'so_number'));
        $this->assertEquals([
            ['status' => 'pending', 'sum_total_amount' => '0.30', 'count_id' => 2],
            ['status' => 'shipped', 'sum_total_amount' => '30.30', 'count_id' => 2],   // SO-1 is on the next page
        ], json_decode(json_encode($page['groups']), true));
        $this->assertSame('{"sum_total_amount":"30.60","count_id":4}', json_encode($page['totals']));
        $this->assertSame(['total' => 4, 'page' => 1, 'per_page' => 3, 'last_page' => 2], $page['meta']);
    }

    public function test_the_lines_of_an_export(): void
    {
        $this->order('SO-1', '1', 'b');
        $this->order('SO-2', '2', 'a');
        $this->order('SO-3', '4', 'a');
        $this->order('SO-4', '8', 'b')->update(['status' => null]);

        $lines = [];
        $this->byStatus()->each(function (Line $line) use (&$lines) {
            $lines[] = [$line->type, $line->values['so_number'] ?? null, $line->values['status'] ?? null, (string) ($line->values['sum_total_amount'] ?? '')];
        });

        // Databases disagree whether nothing comes before or after everything.
        $nothing = [['row', 'SO-4', null, ''], ['subtotal', null, null, '8.00']];
        $rest = [['row', 'SO-2', 'a', ''], ['row', 'SO-3', 'a', ''], ['subtotal', null, 'a', '6.00'], ['row', 'SO-1', 'b', ''], ['subtotal', null, 'b', '1.00']];
        $total = [['total', null, null, '15.00']];
        $this->assertContains($lines, [[...$nothing, ...$rest, ...$total], [...$rest, ...$nothing, ...$total]]);
    }

    public function test_the_groups_can_be_turned_around(): void
    {
        $this->order('SO-1', '1', 'a');
        $this->order('SO-2', '2', 'b');

        $this->assertSame(['b', 'a'], array_column($this->byStatus()->orderBy('status', 'desc')->paginate()->rows, 'status'));
    }

    public function test_one_line_per_group_with_the_true_average(): void
    {
        foreach (['a' => ['1.00', '2.00', '6.00'], 'b' => ['11.00']] as $status => $amounts) {
            foreach ($amounts as $i => $amount) {
                $this->order("{$status}{$i}", $amount, $status, ['items' => $i + 1, 'due_on' => "2026-0{$amount[0]}-01"]);
            }
        }
        $this->order('nothing', '0', 'a')->update(['total_amount' => null]);

        $report = ReportBuilder::model(SalesOrder::class)->groupBy('status')
            ->aggregate(AvgAggregate::make('total_amount'))
            ->aggregate(AvgAggregate::make('items'))
            ->aggregate(CountAggregate::make('total_amount'))
            ->aggregate(MinAggregate::make('total_amount'))
            ->aggregate(MaxAggregate::make('due_on'))
            ->orderBy('avg_total_amount', 'desc');

        $page = json_decode(json_encode($report->paginate(1)), true);
        $this->assertSame('11.0000', $page['rows'][0]['avg_total_amount']);
        $this->assertSame(2, $page['meta']['total']);
        $this->assertSame('5.0000', $page['totals']['avg_total_amount']);   // not 7, the average of 3 and 11
        $this->assertSame([4, '1.00', '2026-06-01'], [$page['totals']['count_total_amount'], $page['totals']['min_total_amount'], $page['totals']['max_due_on']]);

        $total = null;
        $report->each(function (Line $line) use (&$total) {
            $total = $line;
        });
        $this->assertSame(Line::TOTAL, $total->type);
        $this->assertEquals($page['totals'], json_decode(json_encode($total->values), true));
    }

    public function test_an_average_is_rounded_and_not_cut_off(): void
    {
        foreach (['1.00', '2.00', '2.00'] as $i => $amount) {
            $this->order("SO-{$i}", $amount);
        }

        $page = ReportBuilder::model(SalesOrder::class)->groupBy('status')->aggregate(AvgAggregate::make('total_amount'))->paginate();

        $this->assertSame(['1.6667', '1.6667'], [(string) $page->rows[0]['avg_total_amount'], (string) $page->totals['avg_total_amount']]);
    }

    public function test_an_average_of_integers_is_not_cut_off(): void
    {
        foreach ([1, 2] as $items) {
            $this->order("SO-{$items}", '1', 'a', ['items' => $items]);
        }

        $report = ReportBuilder::model(SalesOrder::class)->groupBy('status')->aggregate(AvgAggregate::make('items'));

        $this->assertSame(1.5, (float) $report->paginate()->rows[0]['avg_items']);
        $report->each(fn (Line $line) => $this->assertSame(1.5, (float) $line->values['avg_items']));
    }

    public function test_groups_are_what_the_database_calls_equal(): void
    {
        // MySQL sees one status here, SQLite and PostgreSQL see two. Comparing in PHP would find three.
        foreach (['A', 'a', 'A', 'b'] as $i => $status) {
            $this->order("SO-{$i}", '1', $status);
        }

        $subtotals = [];
        $this->byStatus()->each(function (Line $line) use (&$subtotals) {
            if ($line->type === Line::SUBTOTAL) {
                $subtotals[] = $line->values['count_id'];
            }
        });

        $this->assertSame(4, array_sum($subtotals));
        $this->assertSame(SalesOrder::toBase()->distinct()->count('status'), count($subtotals));
        $this->assertCount(count($subtotals), $this->byStatus()->paginate()->groups);
    }

    public function test_columns_groups_and_order_through_relations(): void
    {
        $asia = Region::create(['name' => 'Asia']);
        $anong = $this->customer('Anong', ['region_id' => $asia->id]);
        $gone = $this->customer('Gone', ['region_id' => $asia->id]);
        $this->order('SO-1', '1', more: ['customer_id' => $gone->id]);
        $this->order('SO-2', '2', more: ['customer_id' => $anong->id]);
        $this->order('SO-3', '4');
        $gone->delete();

        $rows = ReportBuilder::model(SalesOrder::class)
            ->columns(['so_number', 'customer.name', 'customer.region.name' => 'Region', 'status', 'customer.status'])
            ->orderBy('so_number')
            ->paginate();

        $this->assertSame('Region', $rows->headings['customer.region.name']);
        // A deleted customer is not there for $order->customer either.
        $this->assertSame([null, 'Anong', null], array_column($rows->rows, 'customer.name'));
        $this->assertSame([null, 'Asia', null], array_column($rows->rows, 'customer.region.name'));
        $this->assertSame(['shipped', 'shipped', 'shipped'], array_column($rows->rows, 'status'));
        $this->assertSame([null, 'active', null], array_column($rows->rows, 'customer.status'));
    }

    public function test_deleted_records_are_not_counted(): void
    {
        $this->order('SO-1', '1');
        $this->order('SO-2', '2')->delete();

        $page = $this->byStatus()->paginate();

        $this->assertSame([1, '1.00'], [$page->total, (string) $page->totals['sum_total_amount']]);
    }

    public function test_pages_do_not_overlap_when_the_order_is_a_tie(): void
    {
        foreach (range(1, 25) as $i) {
            $this->order("SO-{$i}", '5');
        }
        $report = ReportBuilder::model(SalesOrder::class)->columns(['so_number'])->orderBy('total_amount');

        $seen = [];
        foreach (range(1, 4) as $page) {
            $seen = [...$seen, ...array_column($report->paginate(7, $page)->rows, 'so_number')];
        }

        $this->assertCount(25, array_unique($seen));
        $this->assertStringEndsWith('"id"', str_replace('`', '"', $report->compile()->details()->toSql()));
    }

    public function test_money_is_not_rounded_through_a_float(): void
    {
        if ($this->app['db']->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite itself keeps decimals as floats.');
        }
        $this->order('SO-1', '9007199254740993.10');

        $this->assertSame('9007199254740993.10', (string) $this->byStatus()->paginate()->totals['sum_total_amount']);
    }

    public function test_types_and_the_time_zone_of_the_reader(): void
    {
        config(['app.timezone' => 'UTC']);
        $this->travelTo('2026-03-01 20:30:00');
        $this->order('SO-1', '5', more: ['due_on' => '2026-03-31', 'paid' => true, 'items' => 3]);

        $row = ReportBuilder::model(SalesOrder::class)->columns(['created_at', 'due_on', 'paid', 'items', 'total_amount'])
            ->inTimezone('Asia/Bangkok')->paginate()->rows[0];

        $this->assertSame('2026-03-02 03:30:00', $row['created_at']->format('Y-m-d H:i:s'));
        $this->assertSame(['2026-03-31', true, 3, '5.00'], [(string) $row['due_on'], $row['paid'], $row['items'], (string) $row['total_amount']]);
    }

    public function test_an_empty_report(): void
    {
        $page = $this->byStatus()->paginate();

        $this->assertSame([[], [], 0, 1], [$page->rows, $page->groups, $page->total, $page->lastPage()]);
        $this->byStatus()->each(fn () => $this->fail('There is nothing to show.'));
    }

    /** @param  callable(ReportBuilder): mixed  $build */
    #[DataProvider('nonsense')]
    public function test_a_wrong_definition_is_named(callable $build, string $message): void
    {
        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessage($message);

        $build(ReportBuilder::model(SalesOrder::class))->compile()->details();
    }

    public static function nonsense(): array
    {
        return [
            'nothing to show' => [fn ($r) => $r, 'needs columns or groups'],
            'one to many, would count money twice' => [fn ($r) => $r->columns(['copies.so_number']), 'not a belongsTo relation'],
            'many kinds of targets' => [fn ($r) => $r->columns(['reference.name']), 'not a belongsTo relation'],
            'a method that is no relation' => [fn ($r) => $r->columns(['nothing.name']), 'not a belongsTo relation'],
            'SQL' => [fn ($r) => $r->columns(['id) or (1=1']), 'is not a column'],
            'SQL after a line break' => [fn ($r) => $r->columns(["id\n"]), 'is not a column'],
            'order by a subtotal' => [fn ($r) => $r->columns(['id'])->aggregate(SumAggregate::make('items'))->orderBy('sum_items'), 'cannot be ordered'],
            'order by something that is not grouped' => [fn ($r) => $r->groupBy('status')->orderBy('id'), 'cannot be ordered'],
            'direction' => [fn ($r) => $r->columns(['id'])->orderBy('id', 'desc; drop'), 'is not a direction'],
            'time zone' => [fn ($r) => $r->columns(['id'])->inTimezone('Bangkok'), 'is not a time zone'],
        ];
    }

    private function byStatus(): ReportBuilder
    {
        return ReportBuilder::model(SalesOrder::class)
            ->columns(['so_number', 'total_amount'])
            ->groupBy('status')
            ->aggregate(SumAggregate::make('total_amount', 'Total Revenue'))
            ->aggregate(CountAggregate::make('id', 'Order Count'));
    }
}
