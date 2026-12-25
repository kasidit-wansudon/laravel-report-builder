<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_reports', function (Blueprint $table) {
            $table->id();
            $table->string('name', 200);
            $table->string('slug', 120)->unique();
            $table->string('source', 100);
            $table->json('definition');
            $table->boolean('is_public')->default(false);
            $table->string('created_by', 64)->index();   // text, so numbers, UUIDs and ULIDs all fit
            $table->timestamps();
        });

        Schema::create('report_exports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('report_id')->nullable()->constrained('saved_reports')->nullOnDelete();
            $table->string('name', 200);
            $table->string('format', 10);
            $table->string('status', 10);
            $table->string('disk', 60);
            $table->unsignedInteger('row_count')->nullable();
            $table->string('error', 500)->nullable();
            $table->string('requested_by', 64)->index();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_exports');
        Schema::dropIfExists('saved_reports');
    }
};
