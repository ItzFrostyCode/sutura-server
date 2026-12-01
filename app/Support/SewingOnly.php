<?php

namespace App\Support;

/**
 * SUTURA covers sewing, not printing (user decision 2026-11-30): a bulk order of jerseys or a team uniform is cut and sewn
 * by the shop, and the printed details (jersey number, name on the back, playing position) are not asked or tracked.
 * Mirrors sutura-client/src/lib/sewingOnly.ts.
 */
final class SewingOnly
{
    private const PRINTING_COLUMNS = [
        'jersey number', 'jersey no', 'jersey no.', 'number', 'no', 'no.', 'player number',
        'nickname', 'name on jersey', 'name on back', 'print name', 'printed name', 'surname on jersey',
        'position', 'player position',
    ];

    /** True for a per-person column that only matters for printing (Jersey Number, Nickname, Position…). */
    public static function isPrintingColumn(?string $label): bool
    {
        return in_array(mb_strtolower(trim((string) $label)), self::PRINTING_COLUMNS, true);
    }

    /** A service's list columns without the printing ones. */
    public static function withoutPrinting(array $columns): array
    {
        return array_values(array_filter($columns, fn ($c) => ! self::isPrintingColumn(is_array($c) ? ($c['label'] ?? null) : null)));
    }
}
