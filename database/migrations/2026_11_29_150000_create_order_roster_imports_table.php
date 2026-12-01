<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('order_roster_imports')) {
            Schema::create('order_roster_imports', function (Blueprint $table) {
                $table->id();
                $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
                $table->foreignId('job_order_id')->nullable()->constrained('job_orders')->nullOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();
                $table->string('filename', 255);
                $table->string('file_format', 16)->default('xlsx');
                $table->string('status', 24)->default('pending');
                $table->unsignedInteger('total_rows')->default(0);
                $table->unsignedInteger('processed_rows')->default(0);
                $table->unsignedInteger('valid_rows')->default(0);
                $table->unsignedInteger('error_rows')->default(0);
                $table->longText('staged_rows')->nullable();
                $table->json('errors_summary')->nullable();
                $table->json('summary')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();

                $table->index(['store_id', 'status'], 'order_roster_imports_store_status_idx');
                $table->index(['job_order_id'], 'order_roster_imports_job_idx');
                $table->index(['user_id', 'service_id'], 'order_roster_imports_user_svc_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_roster_imports');
    }
};
