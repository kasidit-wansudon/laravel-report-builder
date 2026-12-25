<?php

namespace OakStack\LaravelReportBuilder\Tests;

use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OakStack\LaravelReportBuilder\ReportBuilder;
use OakStack\LaravelReportBuilder\Saved\SavedReport;
use OakStack\LaravelReportBuilder\Tests\Shop\OrdersOfMyBranch;
use OakStack\LaravelReportBuilder\Tests\Shop\SalesOrder;
use PHPUnit\Framework\Attributes\DataProvider;

class HttpTest extends TestCase
{
    private const REVENUE = [
        'columns' => ['so_number', 'customer.name'],
        'filters' => [
            ['type' => 'select', 'column' => 'status', 'options' => ['pending', 'shipped']],
            ['type' => 'search', 'columns' => ['so_number', 'customer.name'], 'label' => 'Search'],
        ],
        'group_by' => ['status'],
        'aggregates' => [['type' => 'sum', 'column' => 'total_amount', 'label' => 'Revenue']],
        'order_by' => [['key' => 'so_number', 'direction' => 'desc']],
        'timezone' => 'Asia/Bangkok',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->order('N-1', '1', 'shipped');
        $this->order('N-2', '2', 'pending');
        $this->order('N-3', '4', 'shipped');
        $this->order('S-1', '8', 'shipped', ['branch' => 'south']);
        $this->order('X-1', '16', 'shipped', ['branch' => 'shared']);
    }

    public function test_save_open_filter_and_delete(): void
    {
        $this->actingAs($this->user('north'));

        $this->save()->assertCreated()->assertJsonPath('data.slug', 'revenue-by-status');

        $this->getJson('/api/reports/revenue-by-status?filter[status]=shipped&per_page=2')->assertOk()
            ->assertJsonPath('headings.so_number', 'Order')
            ->assertJsonPath('headings.status', 'Status')
            ->assertJsonPath('rows.0', ['status' => 'shipped', 'so_number' => 'X-1', 'customer.name' => null])
            ->assertJsonPath('groups', [['status' => 'shipped', 'sum_total_amount' => '21.00']])
            ->assertJsonPath('totals.sum_total_amount', '21.00')
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('filters.1.type', 'search');

        $this->getJson('/api/reports')->assertJsonCount(1, 'data')->assertJsonPath('sources.orders.columns.status', 'Status');
        $this->deleteJson('/api/reports/revenue-by-status')->assertNoContent();
        $this->getJson('/api/reports/revenue-by-status')->assertNotFound();
    }

    public function test_a_published_report_shows_everybody_their_own_rows(): void
    {
        $this->actingAs($this->user('north'));
        $this->save(['is_public' => true]);

        $this->actingAs($this->user('south'));
        $page = $this->getJson('/api/reports/revenue-by-status')->assertOk();

        $this->assertEqualsCanonicalizing(['S-1', 'X-1'], array_column($page->json('rows'), 'so_number'));
        $page->assertJsonPath('totals.sum_total_amount', '24.00')->assertJsonMissing(['created_by']);
        $this->deleteJson('/api/reports/revenue-by-status')->assertNotFound();
    }

    public function test_private_reports_and_closed_sources_do_not_exist_for_others(): void
    {
        $this->actingAs($this->user('north'));
        $this->save();
        $this->save(['name' => 'For all', 'is_public' => true]);

        $this->actingAs($this->user('south'));
        $this->getJson('/api/reports')->assertJsonCount(1, 'data')->assertJsonPath('data.0.slug', 'for-all');
        $this->getJson('/api/reports/revenue-by-status')->assertNotFound();
        $this->postJson('/api/reports/revenue-by-status/export', ['format' => 'csv'])->assertNotFound();

        $this->actingAs($this->user('guest'));
        $this->getJson('/api/reports')->assertJsonCount(0, 'data')->assertJsonPath('sources', []);
        $this->getJson('/api/reports/for-all')->assertNotFound();
        $this->save()->assertUnprocessable();
    }

    public function test_export_from_start_to_download(): void
    {
        $this->actingAs($owner = $this->user('north'));
        $this->save();

        $id = $this->postJson('/api/reports/revenue-by-status/export', ['format' => 'csv', 'filter' => ['status' => 'pending']])
            ->assertAccepted()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->getJson("/api/reports/exports/{$id}/download")->assertConflict();
        $this->work();
        $this->getJson("/api/reports/exports/{$id}")->assertJsonPath('data.status', 'done')->assertJsonPath('data.row_count', 1);

        $file = $this->get("/api/reports/exports/{$id}/download")->assertOk()->assertDownload('revenue-by-status.csv');
        $this->assertSame('text/csv; charset=UTF-8', $file->headers->get('Content-Type'));
        $this->assertStringContainsString('N-2', $file->streamedContent());
        $this->assertStringNotContainsString('N-1', $file->streamedContent());

        $this->actingAs($this->user('north'));
        $this->getJson("/api/reports/exports/{$id}")->assertNotFound();
        $this->getJson("/api/reports/exports/{$id}/download")->assertNotFound();
        $this->getJson('/api/reports/exports/'.Str::uuid())->assertNotFound();

        $this->actingAs($owner)->deleteJson('/api/reports/revenue-by-status')->assertNoContent();
        $this->get("/api/reports/exports/{$id}/download")->assertOk();
    }

    public function test_names_may_repeat_and_need_no_latin_letters(): void
    {
        $this->actingAs($this->user());

        $slugs = [];
        foreach (['Sales', 'Sales', 'ยอดขาย', 'รายงาน 🎉'] as $name) {
            $slugs[] = $this->save(['name' => $name])->assertCreated()->json('data.slug');
        }

        $this->assertCount(4, array_unique($slugs));
        $this->assertSame('sales', $slugs[0]);
        $this->assertMatchesRegularExpression('/^sales-[a-z0-9]{6}$/', $slugs[1]);
        foreach ($slugs as $slug) {
            $this->getJson("/api/reports/{$slug}")->assertOk();
        }
    }

    /** @param  array  $change  of the definition */
    #[DataProvider('attacks')]
    public function test_a_definition_gets_nothing_the_source_does_not_offer(array $change): void
    {
        $this->actingAs($this->user());

        $this->save(['definition' => array_replace(self::REVENUE, $change)])->assertUnprocessable();

        $this->assertSame(0, SavedReport::count());
    }

    public static function attacks(): array
    {
        return [
            'column' => [['columns' => ['items']]],
            'method of the model' => [['columns' => ['delete.x']]],
            'column of a relation' => [['columns' => ['customer.region_id']]],
            'group' => [['group_by' => ['id']]],
            'aggregate' => [['aggregates' => [['type' => 'max', 'column' => 'deleted_at']]]],
            'kind of aggregate' => [['aggregates' => [['type' => 'sleep(9)--', 'column' => 'status']]]],
            'filter, to guess values' => [['filters' => [['type' => 'search', 'column' => 'reference_type']]]],
            'one of the searched columns' => [['filters' => [['type' => 'search', 'columns' => ['status', 'items']]]]],
            'order, to guess values' => [['order_by' => [['key' => 'items']]]],
            'direction' => [['order_by' => [['key' => 'status', 'direction' => 'asc, items']]]],
            'something new' => [['model' => 'App\\Models\\User']],
            'filter without columns' => [['filters' => [['type' => 'date_range', 'column' => 'created_at', 'columns' => []]]]],
            'answer without a name' => [['input' => ['shipped']]],
            'text instead of a list' => [['columns' => 'status']],
            'nested' => [['columns' => [['status']]]],
            'an endless list' => [['columns' => array_fill(0, 41, 'status')]],
            'time zone' => [['timezone' => 'Mars/Olympus']],
        ];
    }

    public function test_a_column_that_was_withdrawn_closes_the_reports_that_use_it(): void
    {
        $this->actingAs($this->user());
        $this->save();
        SavedReport::first()->update(['definition' => ['columns' => ['items']]]);

        $this->getJson('/api/reports/revenue-by-status')->assertUnprocessable()->assertJsonPath('message', 'There is no column "items".');
    }

    public function test_a_query_the_database_refuses_is_not_saved(): void
    {
        $this->actingAs($this->user());
        $response = $this->save(['definition' => ['group_by' => ['branch'], 'aggregates' => [['type' => 'sum', 'column' => 'status']]]]);

        // Only PostgreSQL minds a sum over text; the others answer 0.
        $strict = DB::getDriverName() === 'pgsql';
        $response->assertStatus($strict ? 422 : 201);
        $this->assertSame($strict ? 0 : 1, SavedReport::count());
    }

    public function test_wrong_filters_look_like_validation_errors(): void
    {
        $this->actingAs($this->user());
        $this->save();

        $this->getJson('/api/reports/revenue-by-status?filter[status]=lost')->assertUnprocessable()->assertJsonValidationErrors('filter.status');
        $this->getJson('/api/reports/revenue-by-status?filter[stauts]=shipped')->assertUnprocessable();
        $this->getJson('/api/reports/revenue-by-status?filter[]=shipped')->assertUnprocessable();
        $this->getJson('/api/reports/revenue-by-status?per_page=100000')->assertUnprocessable();
        $this->getJson('/api/reports/revenue-by-status?page='.PHP_INT_MAX)->assertOk()->assertJsonPath('rows', []);
        $this->postJson('/api/reports/revenue-by-status/export', ['format' => 'exe'])->assertUnprocessable();
    }

    public function test_a_saved_answer_can_be_replaced_by_the_reader(): void
    {
        $this->actingAs($this->user());
        $this->save(['definition' => self::REVENUE + ['input' => ['status' => 'pending']]]);

        $this->assertSame(['N-2'], array_column($this->getJson('/api/reports/revenue-by-status')->json('rows'), 'so_number'));
        $this->getJson('/api/reports/revenue-by-status?filter[status]=shipped')->assertJsonPath('meta.total', 3);
        $this->getJson('/api/reports/revenue-by-status?filter[status]=')->assertJsonPath('meta.total', 4);
    }

    /** A new Laravel application knows its users from the session only, and the group "api" has none. */
    public function test_the_login_of_a_stock_application_is_understood(): void
    {
        $this->getJson('/api/reports')->assertUnauthorized();
        $route = collect(Route::getRoutes())->first(fn ($route) => $route->uri() === 'api/reports');

        $this->assertContains(StartSession::class, $this->app->make('router')->gatherRouteMiddleware($route));
    }

    public function test_a_further_condition_cannot_reopen_what_the_source_hides(): void
    {
        SalesOrder::query()->update(['customer_id' => $this->customer('Anong')->id]);
        $report = ReportBuilder::source(OrdersOfMyBranch::class, $this->user('north'))->columns(['so_number'])
            ->constrain(fn ($query) => $query->select('sales_orders.*')->join('customers', 'customers.id', '=', 'customer_id')
                ->where('customers.name', 'Somchai')->orWhereIn('so_number', ['N-1', 'S-1']));

        $this->assertSame(['N-1'], array_column($report->paginate()->rows, 'so_number'));
    }

    public function test_everything_needs_a_user(): void
    {
        $this->getJson('/api/reports')->assertUnauthorized();
        $this->save()->assertUnauthorized();
        $this->getJson('/api/reports/exports/'.Str::uuid().'/download')->assertUnauthorized();
    }

    private function save(array $change = [])
    {
        return $this->postJson('/api/reports', $change + [
            'name' => 'Revenue by status', 'source' => 'orders', 'definition' => self::REVENUE,
        ]);
    }
}
