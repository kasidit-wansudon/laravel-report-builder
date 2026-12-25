<?php

// Orders of one quarter in memory; prints one page and writes demo/out/orders.{csv,xlsx,pdf}.
// The data is made up, with one customer who tried to be funny.

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OakStack\LaravelReportBuilder\Aggregates\AvgAggregate;
use OakStack\LaravelReportBuilder\Aggregates\CountAggregate;
use OakStack\LaravelReportBuilder\Aggregates\SumAggregate;
use OakStack\LaravelReportBuilder\Filters\DateRangeFilter;
use OakStack\LaravelReportBuilder\Filters\SelectFilter;
use OakStack\LaravelReportBuilder\ReportBuilder;
use OakStack\LaravelReportBuilder\ReportBuilderServiceProvider;
use Orchestra\Testbench\Foundation\Application;

require __DIR__.'/../vendor/autoload.php';

$app = Application::create(options: ['extra' => ['providers' => [ReportBuilderServiceProvider::class]]]);
$app->make('config')->set(['database.default' => 'testing', 'app.timezone' => 'UTC']);

class Customer extends Model
{
    public $timestamps = false;
}

class SalesOrder extends Model
{
    protected $casts = ['total_amount' => 'decimal:2'];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}

Schema::create('customers', function (Blueprint $table) {
    $table->id();
    $table->string('name');
});
Schema::create('sales_orders', function (Blueprint $table) {
    $table->id();
    $table->string('so_number');
    $table->foreignId('customer_id');
    $table->decimal('total_amount', 12, 2);
    $table->string('status');
    $table->timestamps();
});

foreach (['Baan Suan Café', 'Łódź Supplies', '=HYPERLINK("http://evil.example","Refund")'] as $name) {
    Customer::insert(['name' => $name]);
}
for ($i = 0; $i < 60; $i++) {
    SalesOrder::insert([
        'so_number' => sprintf('SO-%04d', $i + 1),
        'customer_id' => $i % 3 + 1,
        'total_amount' => (($i * 7919) % 50000 + 1000) / 100,
        'status' => ['pending', 'shipped', 'shipped', 'delivered'][$i % 4],
        'created_at' => now()->setDate(2026, 1, 1)->startOfDay()->addHours($i * 36),
    ]);
}

// ---- the report

$report = ReportBuilder::model(SalesOrder::class)
    ->columns(['so_number' => 'Order', 'customer.name' => 'Customer', 'total_amount' => 'Amount', 'created_at' => 'Placed'])
    ->filter(DateRangeFilter::make('created_at'))
    ->filter(SelectFilter::make('status', ['pending', 'shipped', 'delivered']))
    ->groupBy('status')
    ->aggregate(SumAggregate::make('total_amount', 'Revenue'))
    ->aggregate(AvgAggregate::make('total_amount', 'Average'))
    ->aggregate(CountAggregate::make('id', 'Orders'))
    ->orderBy('total_amount', 'desc')
    ->inTimezone('America/Mexico_City')
    ->input(['created_at' => ['from' => '2026-01-01', 'to' => '2026-03-31']]);

$page = $report->paginate(5);

foreach ($page->rows as $row) {
    printf("%-10s %-8s %8s  %s  %s\n", $row['status'], $row['so_number'], $row['total_amount'], $row['created_at']->format('Y-m-d H:i'), $row['customer.name']);
}
echo "Page 1 of {$page->lastPage()}\n\n";

foreach ($page->groups as $group) {
    echo "{$group['status']}: {$group['count_id']} orders, {$group['sum_total_amount']}\n";
}
echo "Everything: {$page->totals['count_id']} orders, {$page->totals['sum_total_amount']}\n\n";

@mkdir(__DIR__.'/out');

foreach (['csv' => 'csv', 'excel' => 'xlsx', 'pdf' => 'pdf'] as $format => $extension) {
    $rows = $report->writeTo(__DIR__."/out/orders.{$extension}", $format, 'Orders, first quarter');
    echo "demo/out/orders.{$extension}: {$rows} orders\n";
}
