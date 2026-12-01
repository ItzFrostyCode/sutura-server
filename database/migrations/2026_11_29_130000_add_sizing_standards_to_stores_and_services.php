<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            if (! Schema::hasColumn('stores', 'standard_size_chart')) {
                $table->json('standard_size_chart')->nullable()->after('operating_hours');
            }
            if (! Schema::hasColumn('stores', 'size_guide')) {
                $table->json('size_guide')->nullable()->after('standard_size_chart');
            }
        });

        Schema::table('services', function (Blueprint $table) {
            if (! Schema::hasColumn('services', 'standard_size_chart')) {
                $table->json('standard_size_chart')->nullable()->after('size_chart_rows');
            }
            if (! Schema::hasColumn('services', 'size_guide')) {
                $table->json('size_guide')->nullable()->after('standard_size_chart');
            }
        });
    }

    public function down(): void
    {
        Schema::table('services', function (Blueprint $table) {
            foreach (['size_guide', 'standard_size_chart'] as $col) {
                if (Schema::hasColumn('services', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('stores', function (Blueprint $table) {
            foreach (['size_guide', 'standard_size_chart'] as $col) {
                if (Schema::hasColumn('stores', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
