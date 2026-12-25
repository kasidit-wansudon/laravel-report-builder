<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('regions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('status')->default('active');   // the same name as in sales_orders
            $table->foreignId('region_id')->nullable();
            $table->softDeletes();
        });

        Schema::create('sales_orders', function (Blueprint $table) {
            $table->id();
            $table->string('so_number');
            $table->foreignId('customer_id')->nullable();
            $table->nullableMorphs('reference');
            $table->decimal('total_amount', 18, 2)->nullable();
            $table->string('status')->nullable();
            $table->string('branch')->default('north');
            $table->integer('items')->default(1);
            $table->date('due_on')->nullable();
            $table->boolean('paid')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_orders');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('regions');
    }
};
