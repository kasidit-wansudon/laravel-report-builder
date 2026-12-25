<?php

namespace OakStack\LaravelReportBuilder\Tests\Shop;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class SalesOrder extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    protected $casts = ['total_amount' => 'decimal:2', 'items' => 'integer', 'due_on' => 'date', 'paid' => 'boolean'];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    public function copies(): HasMany
    {
        return $this->hasMany(self::class, 'customer_id', 'customer_id');
    }
}
