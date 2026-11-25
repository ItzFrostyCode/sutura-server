<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Combo packages were removed from the product: one order is for one service or design.
return new class extends Migration
{
    /**
     * Combo packages are no longer offered (one order is one service or design), but their tables and rows are
     * kept: a database that still holds combos and their ratings keeps them, unused. Dropping them is a separate,
     * deliberate step if the team ever wants it.
     */
    public function up(): void
    {
        //
    }

    public function down(): void
    {
        // Not restorable: the feature and its data are gone on purpose.
    }
};
