<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sizing_resources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('kind', 32);
            $table->json('images')->nullable();
            $table->json('standard_size_chart')->nullable();
            $table->json('size_guide')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'kind']);
        });

        Schema::create('service_sizing_resource', function (Blueprint $table) {
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sizing_resource_id')->constrained()->cascadeOnDelete();
            $table->primary(['service_id', 'sizing_resource_id']);
        });

        Schema::create('service_package_sizing_resource', function (Blueprint $table) {
            $table->foreignId('service_package_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sizing_resource_id')->constrained()->cascadeOnDelete();
            $table->primary(['service_package_id', 'sizing_resource_id']);
        });

        Schema::create('catalog_item_sizing_resource', function (Blueprint $table) {
            $table->foreignId('catalog_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sizing_resource_id')->constrained()->cascadeOnDelete();
            $table->primary(['catalog_item_id', 'sizing_resource_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_item_sizing_resource');
        Schema::dropIfExists('service_package_sizing_resource');
        Schema::dropIfExists('service_sizing_resource');
        Schema::dropIfExists('sizing_resources');
    }
};
