<?php

use App\Support\SewingOnly;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SUTURA covers sewing, not printing (2026-11-30): the per-person printing columns a few services still had (Jersey
 * Number, Nickname, Position) are taken off. Orders already placed keep whatever they recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('services')->whereNotNull('roster_fields')->select(['id', 'roster_fields'])->orderBy('id')
            ->each(function ($row) {
                $columns = json_decode((string) $row->roster_fields, true);
                if (! is_array($columns)) {
                    return;
                }
                $kept = SewingOnly::withoutPrinting($columns);
                if (count($kept) !== count($columns)) {
                    DB::table('services')->where('id', $row->id)->update([
                        'roster_fields' => $kept === [] ? null : json_encode($kept, JSON_UNESCAPED_UNICODE),
                    ]);
                }
            });
    }

    public function down(): void
    {
        // The printing columns are not put back.
    }
};
