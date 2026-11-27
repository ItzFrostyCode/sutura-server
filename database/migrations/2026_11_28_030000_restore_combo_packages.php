<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Combo packages come back (2026-11-28): the shop dashboard is the team lead's again, and his Services page has a
 * Packages tab. 2026_10_16_300000_drop_combo_packages removed these tables on this system; this puts them back with
 * the team lead's final shape (his create / image / category / requirements migrations in one). Only what is
 * missing is created, so it is safe on a database that still has them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('service_packages')) {
            Schema::create('service_packages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('store_id')->constrained()->cascadeOnDelete();
                $table->string('name');
                $table->text('description')->nullable();
                $table->string('service_category', 60)->nullable();
                $table->string('image_url', 2048)->nullable();
                $table->decimal('bundle_price', 10, 2)->nullable();
                $table->boolean('is_active')->default(true);
                $table->string('measurement_requirement', 16)->nullable();
                $table->string('fitting_requirement', 16)->nullable();
                $table->string('payment_policy', 16)->nullable();
                $table->unsignedTinyInteger('payment_policy_percent')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('service_package_items')) {
            Schema::create('service_package_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('service_package_id')->constrained()->cascadeOnDelete();
                $table->foreignId('service_id')->constrained()->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['service_package_id', 'service_id']);
            });
        }

        if (! Schema::hasTable('service_package_reviews')) {
            Schema::create('service_package_reviews', function (Blueprint $table) {
                $table->id();
                $table->foreignId('service_package_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->integer('rating')->comment('1 to 5 stars');
                $table->timestamps();
                $table->unique(['service_package_id', 'user_id']);
            });
        }

        foreach (['appointments', 'job_orders'] as $table) {
            if (! Schema::hasColumn($table, 'service_package_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->foreignId('service_package_id')->nullable()->after('service_id')->constrained('service_packages')->nullOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['appointments', 'job_orders'] as $table) {
            if (Schema::hasColumn($table, 'service_package_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropConstrainedForeignId('service_package_id');
                });
            }
        }
        Schema::dropIfExists('service_package_reviews');
        Schema::dropIfExists('service_package_items');
        Schema::dropIfExists('service_packages');
    }
};
