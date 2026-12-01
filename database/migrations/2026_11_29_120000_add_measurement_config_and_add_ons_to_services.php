<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two settings a shop gives each service (2026-11-29), both optional so existing services keep working:
 * - measurement_config: which body measurements an order of the service asks for (App\Support\MeasurementTemplates);
 *   null = worked out from what the service already says, until the shop saves its own.
 * - add_ons: extras a customer can add to an order, each with its own price per piece (e.g. Lining +₱200).
 * Orders keep a copy of both in their custom_order_data, so editing a service never changes an older order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->json('measurement_config')->nullable()->after('roster_fields');
            $table->json('add_ons')->nullable()->after('measurement_config');
        });
    }

    public function down(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->dropColumn(['measurement_config', 'add_ons']);
        });
    }
};
