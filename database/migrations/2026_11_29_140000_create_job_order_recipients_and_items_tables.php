<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('job_order_recipients')) {
            Schema::create('job_order_recipients', function (Blueprint $table) {
                $table->id();
                $table->foreignId('job_order_id')->constrained('job_orders')->cascadeOnDelete();
                $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
                $table->unsignedInteger('sort_order')->default(0);
                $table->string('name', 255);
                $table->string('gender', 20)->nullable();
                $table->string('cut', 40)->nullable();
                $table->json('extra')->nullable();
                $table->boolean('completed')->default(false);
                $table->timestamps();

                $table->index(['job_order_id', 'sort_order'], 'jo_recipients_order_sort_idx');
                $table->index(['job_order_id', 'name'], 'jo_recipients_order_name_idx');
            });
        }

        if (! Schema::hasTable('job_order_items')) {
            Schema::create('job_order_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('job_order_id')->constrained('job_orders')->cascadeOnDelete();
                $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
                $table->foreignId('recipient_id')->nullable()->constrained('job_order_recipients')->cascadeOnDelete();
                $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();
                $table->foreignId('service_pricing_id')->nullable()->constrained('service_pricing')->nullOnDelete();
                $table->foreignId('measurement_id')->nullable()->constrained('measurements')->nullOnDelete();
                $table->string('garment_part', 32)->default('one_piece');
                $table->string('option_label', 120)->nullable();
                $table->string('sold_as', 16)->default('garment');
                $table->unsignedTinyInteger('garments_per_unit')->default(1);
                $table->string('cut', 40)->nullable();
                $table->string('sizing_method', 24)->default('standard');
                $table->string('standard_size', 50)->nullable();
                $table->string('standard_size_bottom', 50)->nullable();
                $table->unsignedInteger('quantity')->default(1);
                $table->unsignedInteger('garment_count')->default(1);
                $table->decimal('unit_price', 10, 2)->default(0);
                $table->decimal('add_on_total', 10, 2)->default(0);
                $table->decimal('line_total', 10, 2)->default(0);
                $table->json('measurement_snapshot')->nullable();
                $table->string('sleeve_style', 40)->nullable();
                $table->text('notes')->nullable();
                $table->unsignedInteger('completed_qty')->default(0);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();

                $table->index(['job_order_id', 'recipient_id'], 'jo_items_order_recipient_idx');
                $table->index(['job_order_id', 'garment_part', 'standard_size'], 'jo_items_matrix_idx');
                $table->index(['store_id', 'job_order_id'], 'jo_items_store_order_idx');
            });
        }

        Schema::table('job_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('job_orders', 'uses_normalized_items')) {
                $table->boolean('uses_normalized_items')->default(false)->after('quantity');
            }
            if (! Schema::hasColumn('job_orders', 'roster_summary')) {
                $table->json('roster_summary')->nullable()->after('uses_normalized_items');
            }
        });
    }

    public function down(): void
    {
        Schema::table('job_orders', function (Blueprint $table) {
            foreach (['roster_summary', 'uses_normalized_items'] as $col) {
                if (Schema::hasColumn('job_orders', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::dropIfExists('job_order_items');
        Schema::dropIfExists('job_order_recipients');
    }
};
