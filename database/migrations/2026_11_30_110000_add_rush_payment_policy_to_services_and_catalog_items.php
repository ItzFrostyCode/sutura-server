<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a rush order is paid when ordering online (2026-11-30): the shop sets it per service and per design, apart from
 * the usual rule — full payment or a 50% deposit. Null = the same as the usual rule (a design without one follows its
 * service). There are no weekly or monthly payments: an online order is paid when it is placed.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['services', 'catalog_items'] as $table) {
            if (! Schema::hasColumn($table, 'rush_payment_policy')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->string('rush_payment_policy', 10)->nullable()->after('payment_policy_percent');
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['services', 'catalog_items'] as $table) {
            if (Schema::hasColumn($table, 'rush_payment_policy')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('rush_payment_policy'));
            }
        }
    }
};
