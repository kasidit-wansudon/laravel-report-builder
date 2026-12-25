<?php

namespace OakStack\LaravelReportBuilder\Tests;

use Illuminate\Support\Facades\DB;
use OakStack\LaravelReportBuilder\Exceptions\InvalidInput;
use OakStack\LaravelReportBuilder\Filters\DateRangeFilter;
use OakStack\LaravelReportBuilder\Filters\Filter;
use OakStack\LaravelReportBuilder\Filters\MultiSelectFilter;
use OakStack\LaravelReportBuilder\Filters\NumberRangeFilter;
use OakStack\LaravelReportBuilder\Filters\SearchFilter;
use OakStack\LaravelReportBuilder\Filters\SelectFilter;
use OakStack\LaravelReportBuilder\ReportBuilder;
use OakStack\LaravelReportBuilder\Tests\Shop\SalesOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

class FilterTest extends TestCase
{
    public function test_the_last_day_of_a_range_counts_to_its_last_second(): void
    {
        foreach (['2026-01-31 23:59:59', '2026-02-01 00:00:00', '2026-02-28 23:59:59', '2026-03-01 00:00:00'] as $time) {
            $this->order($time, '1', more: ['created_at' => $time]);
        }

        $filter = DateRangeFilter::make('created_at');
        $this->assertSame(['2026-02-01 00:00:00', '2026-02-28 23:59:59'], $this->found($filter, ['from' => '2026-02-01', 'to' => '2026-02-28']));
        $this->assertCount(3, $this->found($filter, ['from' => '2026-02-01']));
        $this->assertCount(1, $this->found($filter, ['to' => '2026-01-31', 'from' => '']));
    }

    public function test_a_day_begins_where_the_reader_lives(): void
    {
        config(['app.timezone' => 'UTC']);
        foreach (['2026-01-31 16:59:59', '2026-01-31 17:00:00', '2026-02-01 16:59:59', '2026-02-01 17:00:00'] as $time) {
            $this->order($time, '1', more: ['created_at' => $time]);
        }

        $this->assertSame(
            ['2026-01-31 17:00:00', '2026-02-01 16:59:59'],
            $this->found(DateRangeFilter::make('created_at'), ['from' => '2026-02-01', 'to' => '2026-02-01'], 'Asia/Bangkok'),
        );
    }

    public function test_the_day_of_a_clock_change_has_25_hours(): void
    {
        config(['app.timezone' => 'UTC']);
        foreach (['2026-10-24 22:00:00', '2026-10-25 22:59:59', '2026-10-25 23:00:00'] as $time) {
            $this->order($time, '1', more: ['created_at' => $time]);
        }

        $this->assertSame(
            ['2026-10-24 22:00:00', '2026-10-25 22:59:59'],
            $this->found(DateRangeFilter::make('created_at'), ['from' => '2026-10-25', 'to' => '2026-10-25'], 'Europe/Berlin'),
        );
    }

    public function test_a_plain_date_knows_no_time_zone(): void
    {
        foreach (['2026-01-31', '2026-02-01', '2026-02-02'] as $day) {
            $this->order($day, '1', more: ['due_on' => $day]);
        }

        $this->assertSame(['2026-02-01'], $this->found(DateRangeFilter::make('due_on'), ['from' => '2026-02-01', 'to' => '2026-02-01'], 'America/Mexico_City'));
    }

    public function test_search_takes_the_text_as_it_is(): void
    {
        $customer = $this->customer('50% OFF_Club!');
        $this->order('SO-1', '1', more: ['customer_id' => $customer->id]);
        $this->order('SO-501', '1');
        $filter = SearchFilter::make(['so_number', 'customer.name']);

        $this->assertSame(['SO-1', 'SO-501'], $this->found($filter, '50'));
        $this->assertSame(['SO-1'], $this->found($filter, '50%'));
        $this->assertSame(['SO-1'], $this->found($filter, 'off_c'));
        $this->assertSame([], $this->found($filter, 'offxc'));
        $this->assertSame(['SO-1'], $this->found($filter, 'CLUB!'));
        $this->assertSame([], $this->found($filter, "' or 1=1 --"));
        $this->assertSame([], $this->found($filter, 'a\\'));
    }

    public function test_search_finds_what_was_copied_from_the_screen(): void
    {
        $this->order('Łódź 1', '1');

        $this->assertSame(['Łódź 1'], $this->found(SearchFilter::make('so_number'), 'Łódź'));   // SQLite lowers a to z only
    }

    public function test_several_filters_have_to_agree(): void
    {
        $this->order('SO-1', '1', 'pending');
        $this->order('SO-2', '1', 'shipped');

        $report = ReportBuilder::model(SalesOrder::class)->columns(['so_number'])
            ->filter(SelectFilter::make('status', ['shipped']))
            ->filter(SearchFilter::make(['so_number', 'customer.name']))
            ->input(['status' => 'shipped', 'so_number' => 'SO']);

        $this->assertSame(['SO-2'], array_column($report->paginate()->rows, 'so_number'));
    }

    public function test_select_and_multi_select(): void
    {
        $this->order('SO-1', '1', 'pending');
        $this->order('SO-2', '1', 'shipped');
        $this->order('SO-3', '1', 'cancelled');

        $this->assertSame(['SO-2'], $this->found(SelectFilter::make('status', ['pending', 'shipped']), 'shipped'));
        $this->assertSame(['SO-1', 'SO-3'], $this->found(MultiSelectFilter::make('status', ['pending' => 'Open', 'cancelled' => 'Void']), ['pending', 'cancelled']));
    }

    public function test_numbers_are_compared_as_numbers(): void
    {
        foreach (['9.00', '10.00', '100.00', '100.01'] as $amount) {
            $this->order($amount, $amount);
        }

        $this->assertSame(['10.00', '100.00'], $this->found(NumberRangeFilter::make('total_amount'), ['min' => '9.5', 'max' => 100]));
        $this->assertCount(4, $this->found(NumberRangeFilter::make('total_amount'), ['min' => '-1']));
        $this->assertCount(4, $this->found(NumberRangeFilter::make('items'), ['min' => '0.5', 'max' => '1.5']));   // a column of integers
    }

    public function test_filters_stay_outside_of_the_conditions_of_the_model(): void
    {
        $this->order('SO-1', '1', 'pending');
        $this->order('SO-2', '1', 'shipped');

        $report = ReportBuilder::model(SalesOrder::class)->columns(['so_number'])
            ->constrain(fn ($query) => $query->where('so_number', 'SO-1')->orWhere('so_number', 'SO-2'))
            ->filter(SelectFilter::make('status', ['shipped']))->input(['status' => 'shipped']);

        $this->assertSame(['SO-2'], array_column($report->paginate()->rows, 'so_number'));
    }

    public function test_blank_fields_of_a_form_do_not_filter(): void
    {
        DB::enableQueryLog();

        foreach (['', null, [], ['from' => '', 'to' => null]] as $blank) {
            $this->found(DateRangeFilter::make('created_at'), $blank);
        }

        $this->assertSame([], array_merge(...array_column(DB::getQueryLog(), 'bindings')));
    }

    #[DataProvider('nonsense')]
    public function test_nonsense_is_refused_and_not_ignored(Filter $filter, mixed $value, string $message): void
    {
        $this->expectException(InvalidInput::class);
        $this->expectExceptionMessage($message);

        $this->found($filter, $value);
    }

    public static function nonsense(): array
    {
        $date = DateRangeFilter::make('created_at', 'Created');
        $status = SelectFilter::make('status', ['shipped', '1']);
        $amount = NumberRangeFilter::make('total_amount');

        return [
            'no such day' => [$date, ['from' => '2026-02-31'], 'Created: "2026-02-31" is not a date'],
            'other notation' => [$date, ['from' => '31/01/2026'], 'is not a date'],
            'before the calendar of the database' => [$date, ['from' => '0001-01-01'], 'is not a date'],
            'relative date' => [$date, ['from' => 'yesterday'], 'is not a date'],
            'backwards' => [$date, ['from' => '2026-02-02', 'to' => '2026-02-01'], '"from" is after "to"'],
            'a single day' => [$date, '2026-01-01', 'expected "from" and "to"'],
            'misspelt part' => [$date, ['form' => '2026-01-01'], 'expected "from" and "to"'],
            'nested' => [$date, ['from' => ['2026-01-01']], 'is not a single value'],
            'not an option' => [$status, 'secret', 'not one of the options'],
            'a list for a single choice' => [$status, ['shipped'], 'not one of the options'],
            'true is not "1"' => [$status, true, 'not one of the options'],
            'one wrong option of several' => [MultiSelectFilter::make('status', ['a', 'b']), ['a', 'c'], 'not one of the options'],
            'words' => [$amount, ['min' => 'ten'], 'is not a number'],
            'infinite' => [$amount, ['max' => '1e999'], 'is not a number'],
            'greater than max' => [$amount, ['min' => 10, 'max' => 9], '"min" is greater than "max"'],
            'text as a list' => [SearchFilter::make('so_number'), ['x'], 'expected text'],
        ];
    }

    #[TestWith([['stauts' => 'shipped']])]
    #[TestWith([['shipped']])] // ?filter[]=shipped
    public function test_an_answer_without_a_question(array $input): void
    {
        $this->expectException(InvalidInput::class);

        ReportBuilder::model(SalesOrder::class)->columns(['id'])->input($input);
    }

    public function test_a_form_can_be_drawn_from_the_description(): void
    {
        $this->assertSame(
            ['key' => 'status', 'type' => 'multi_select', 'label' => 'Status', 'options' => [['value' => 'a', 'label' => 'Open']]],
            MultiSelectFilter::make('status', ['a' => 'Open'])->describe(),
        );
        $this->assertSame(['key' => 'customer.name', 'type' => 'search', 'label' => 'Customer Name'], SearchFilter::make('customer.name')->describe());
    }

    /** @return list<string> the order numbers that are left */
    private function found(Filter $filter, mixed $value, string $timezone = 'UTC'): array
    {
        return array_column(ReportBuilder::model(SalesOrder::class)
            ->columns(['so_number'])
            ->filter($filter)
            ->input([$filter->key() => $value])
            ->inTimezone($timezone)
            ->orderBy('id')
            ->paginate()->rows, 'so_number');
    }
}
