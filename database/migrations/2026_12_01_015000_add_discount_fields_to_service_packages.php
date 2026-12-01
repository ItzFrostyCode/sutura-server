<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('service_packages')) {
            return;
        }

        $addSalePercent = ! Schema::hasColumn('service_packages', 'sale_percent');
        $addStartsAt = ! Schema::hasColumn('service_packages', 'sale_starts_at');
        $addEndsAt = ! Schema::hasColumn('service_packages', 'sale_ends_at');

        if ($addSalePercent || $addStartsAt || $addEndsAt) {
            Schema::table('service_packages', function (Blueprint $table) use ($addSalePercent, $addStartsAt, $addEndsAt) {
                if ($addSalePercent) {
                    $table->unsignedTinyInteger('sale_percent')->nullable();
                }
                if ($addStartsAt) {
                    $table->date('sale_starts_at')->nullable();
                }
                if ($addEndsAt) {
                    $table->date('sale_ends_at')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('service_packages')) {
            return;
        }

        $columns = array_values(array_filter(
            ['sale_percent', 'sale_starts_at', 'sale_ends_at'],
            fn (string $column) => Schema::hasColumn('service_packages', $column),
        ));

        if ($columns) {
            Schema::table('service_packages', fn (Blueprint $table) => $table->dropColumn($columns));
        }
    }
};
