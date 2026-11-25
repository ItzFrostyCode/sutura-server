<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The bulk-order cutting stage is called "mass_cutting" now (no printing/sublimation in a tailoring shop).
 * Orders saved with the old "mass_cutting_printing" value move to the new one, including an order on hold
 * that will go back to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('job_orders')->where('status', 'mass_cutting_printing')->update(['status' => 'mass_cutting']);
        DB::table('job_orders')->where('status_before_hold', 'mass_cutting_printing')->update(['status_before_hold' => 'mass_cutting']);
    }

    public function down(): void
    {
        // Nothing to undo: the old value is no longer a status.
    }
};
