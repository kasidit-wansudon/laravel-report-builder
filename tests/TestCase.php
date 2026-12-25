<?php

namespace OakStack\LaravelReportBuilder\Tests;

use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OakStack\LaravelReportBuilder\ReportBuilderServiceProvider;
use OakStack\LaravelReportBuilder\Tests\Shop\Customer;
use OakStack\LaravelReportBuilder\Tests\Shop\OrdersOfMyBranch;
use OakStack\LaravelReportBuilder\Tests\Shop\SalesOrder;
use Orchestra\Testbench\Attributes\WithMigration;
use Orchestra\Testbench\TestCase as Testbench;

#[WithMigration('laravel', 'queue')]
abstract class TestCase extends Testbench
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [ReportBuilderServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'database.default' => $database = getenv('TEST_DB') ?: 'testing',
            'queue.default' => 'database',
            'queue.failed' => ['driver' => 'database-uuids', 'database' => $database, 'table' => 'failed_jobs'],
            'report-builder.sources' => ['orders' => OrdersOfMyBranch::class],
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Shop/migrations');
    }

    protected function order(string $number, string $amount, string $status = 'shipped', array $more = []): SalesOrder
    {
        return SalesOrder::create([
            'so_number' => $number, 'total_amount' => $amount, 'status' => $status, ...$more,
        ]);
    }

    protected function customer(string $name, array $more = []): Customer
    {
        return Customer::create(['name' => $name, ...$more]);
    }

    protected function user(string $branch = 'north'): User
    {
        return User::forceCreate(['name' => $branch, 'email' => uniqid().'@example.com', 'password' => '-']);
    }

    protected function work(): void
    {
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);
    }
}
