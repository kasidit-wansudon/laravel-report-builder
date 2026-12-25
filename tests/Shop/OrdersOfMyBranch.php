<?php

namespace OakStack\LaravelReportBuilder\Tests\Shop;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use OakStack\LaravelReportBuilder\ReportSource;

/** Users see the orders of their branch, which is what their name says. "guest" sees no reports. */
class OrdersOfMyBranch extends ReportSource
{
    public function model(): string
    {
        return SalesOrder::class;
    }

    public function columns(): array
    {
        return ['so_number' => 'Order', 'customer.name' => 'Customer', 'total_amount', 'status', 'branch', 'created_at'];
    }

    public function allows(Authenticatable $user): bool
    {
        return $user->name !== 'guest';
    }

    public function visible(Builder $query, Authenticatable $user): void
    {
        $query->where('branch', $user->name)->orWhere('branch', 'shared');
    }
}
