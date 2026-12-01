<?php

namespace App\Support;

use App\Models\Service;
use App\Models\Store;

/**
 * Curated default Standard Size Chart (XS–XXL) and visual Size Guide specs,
 * merged with each Shop Owner's customized chart and optional per-service override.
 */
final class StandardSizeCharts
{
    public const DEFAULT_SIZES = ['XS', 'S', 'M', 'L', 'XL', 'XXL'];

    public const SPECIAL_SIZES = ['Custom Fit', 'Measure at shop'];

    public const CUTS = ["Unisex", "Men's", "Ladies'", "Kids"];

    public const CHART_COLUMNS = [
        ['key' => 'chest', 'label' => 'Chest', 'part' => 'top'],
        ['key' => 'waist', 'label' => 'Waist', 'part' => 'both'],
        ['key' => 'hips', 'label' => 'Hips', 'part' => 'bottom'],
        ['key' => 'shoulders', 'label' => 'Shoulders', 'part' => 'top'],
        ['key' => 'top_length', 'label' => 'Top Length', 'part' => 'top'],
        ['key' => 'pants_length', 'label' => 'Pants Length', 'part' => 'bottom'],
    ];

    /** Baseline tailored measurements in inches (or scaled cleanly to cm). */
    public static function defaultChart(string $unit = 'in'): array
    {
        $unit = $unit === 'cm' ? 'cm' : 'in';
        $factor = $unit === 'cm' ? 2.54 : 1.0;
        $base = [
            'XS' => ['chest' => 34, 'waist' => 27, 'hips' => 35, 'shoulders' => 15.5, 'top_length' => 25, 'pants_length' => 38],
            'S' => ['chest' => 36, 'waist' => 29, 'hips' => 37, 'shoulders' => 16.5, 'top_length' => 26, 'pants_length' => 39],
            'M' => ['chest' => 38, 'waist' => 31, 'hips' => 39, 'shoulders' => 17.5, 'top_length' => 27, 'pants_length' => 40],
            'L' => ['chest' => 41, 'waist' => 34, 'hips' => 41, 'shoulders' => 18.5, 'top_length' => 28, 'pants_length' => 41],
            'XL' => ['chest' => 44, 'waist' => 37, 'hips' => 44, 'shoulders' => 19.5, 'top_length' => 29, 'pants_length' => 42],
            'XXL' => ['chest' => 47, 'waist' => 40, 'hips' => 47, 'shoulders' => 20.5, 'top_length' => 30, 'pants_length' => 42.5],
        ];

        $rows = [];
        foreach ($base as $size => $vals) {
            $scaled = [];
            foreach ($vals as $k => $v) {
                $scaled[$k] = round($v * $factor, $unit === 'cm' ? 1 : 2);
            }
            $rows[] = ['size' => $size, 'cut' => 'Unisex', 'values' => $scaled, 'notes' => ''];
        }

        return [
            'unit' => $unit,
            'columns' => self::CHART_COLUMNS,
            'rows' => $rows,
            'enabled_sizes' => self::DEFAULT_SIZES,
            'images' => [],
            'is_default' => true,
        ];
    }

    /** Built-in visual body measuring guide explaining how to take accurate measurements. */
    public static function defaultGuide(): array
    {
        return [
            'title' => 'How to take your measurements',
            'intro' => 'Use a flexible tape measure snug against light clothing, keeping the tape level around the body.',
            'fit_tip' => 'Between two sizes? Pick the larger one, or enter your own measurements instead.',
            'images' => [],
            'diagram_mode' => 'system',
            'steps' => [
                [
                    'key' => 'chest',
                    'label' => 'Chest / Bust',
                    'area' => 'top',
                    'instruction' => 'Measure horizontally around the fullest part of your chest under the arms, keeping shoulder blades relaxed.',
                ],
                [
                    'key' => 'shoulders',
                    'label' => 'Shoulder width',
                    'area' => 'top',
                    'instruction' => 'Measure across the upper back from one outer shoulder bone tip to the other.',
                ],
                [
                    'key' => 'sleeve_length',
                    'label' => 'Sleeve length',
                    'area' => 'top',
                    'instruction' => 'With your arm slightly bent at your side, measure from the shoulder seam down to the wrist bone.',
                ],
                [
                    'key' => 'top_length',
                    'label' => 'Top / Shirt length',
                    'area' => 'top',
                    'instruction' => 'Measure straight down the back from the base of the collar to where you want the hem to finish.',
                ],
                [
                    'key' => 'waist',
                    'label' => 'Waist',
                    'area' => 'bottom',
                    'instruction' => 'Measure around your natural waistline (just above the belly button) without pulling the tape too tight.',
                ],
                [
                    'key' => 'hips',
                    'label' => 'Hips / Seat',
                    'area' => 'bottom',
                    'instruction' => 'Stand with feet together and measure horizontally around the widest part of the hips and seat.',
                ],
                [
                    'key' => 'pants_length',
                    'label' => 'Pants outseam length',
                    'area' => 'bottom',
                    'instruction' => 'Measure straight down the outer leg from the waistband to the desired ankle or shoe break.',
                ],
                [
                    'key' => 'inseam',
                    'label' => 'Inseam',
                    'area' => 'bottom',
                    'instruction' => 'Measure down the inside leg from the crotch seam to the bottom ankle hem.',
                ],
            ],
            'is_default' => true,
        ];
    }

    /**
     * Resolves effective chart + visual guide + valid standard size tokens for a store
     * and optional service (service overrides store overrides system default).
     */
    public static function resolve(?Store $store, ?Service $service = null): array
    {
        $defaultUnit = $store?->default_measurement_unit ?: 'in';
        $chart = self::defaultChart($defaultUnit);

        if ($store && is_array($store->standard_size_chart) && ! empty($store->standard_size_chart['rows'])) {
            $chart = self::normalizeChart($store->standard_size_chart, $defaultUnit, false);
        }

        if ($service) {
            if (is_array($service->standard_size_chart) && ! empty($service->standard_size_chart['rows'])) {
                $chart = self::normalizeChart($service->standard_size_chart, $chart['unit'], false);
            } elseif (! empty($service->size_chart_rows) && is_array($service->size_chart_rows)) {
                $cols = array_values(array_map(
                    fn ($c) => ['key' => self::slug((string) $c), 'label' => (string) $c, 'part' => 'both'],
                    (array) ($service->size_chart_columns ?? [])
                ));
                $rows = [];
                foreach ($service->size_chart_rows as $r) {
                    $sz = trim((string) ($r['size'] ?? ''));
                    if ($sz === '') {
                        continue;
                    }
                    $vals = [];
                    foreach ((array) ($r['values'] ?? []) as $idx => $val) {
                        $colKey = $cols[$idx]['key'] ?? "col_{$idx}";
                        $vals[$colKey] = is_numeric($val) ? (float) $val : (string) $val;
                    }
                    $rows[] = ['size' => $sz, 'cut' => 'Unisex', 'values' => $vals, 'notes' => ''];
                }
                if ($rows !== []) {
                    $chart = [
                        'unit' => $chart['unit'],
                        'columns' => $cols ?: $chart['columns'],
                        'rows' => $rows,
                        'enabled_sizes' => array_values(array_unique(array_column($rows, 'size'))),
                        'images' => [],
                        'is_default' => false,
                    ];
                }
            }
        }

        $guide = self::defaultGuide();
        if ($store && is_array($store->size_guide) && ! empty($store->size_guide)) {
            $guide = self::normalizeGuide($store->size_guide, false);
        }
        if ($service && is_array($service->size_guide) && ! empty($service->size_guide)) {
            $guide = self::normalizeGuide($service->size_guide, false);
        }

        $availableSizes = array_values(array_unique(array_filter(array_map(
            fn ($r) => trim((string) ($r['size'] ?? '')),
            (array) ($chart['rows'] ?? [])
        ))));
        if ($availableSizes === []) {
            $availableSizes = self::DEFAULT_SIZES;
        }

        return [
            'standard_size_chart' => $chart,
            'size_guide' => $guide,
            'available_sizes' => $availableSizes,
            'special_sizes' => self::SPECIAL_SIZES,
            'cuts' => self::CUTS,
        ];
    }

    public static function normalizeChart(array $input, string $fallbackUnit = 'in', bool $isDefault = false): array
    {
        $unit = in_array($input['unit'] ?? $fallbackUnit, ['in', 'cm'], true)
            ? (string) ($input['unit'] ?? $fallbackUnit)
            : 'in';

        // Columns keep the order they come in (the shop's left-to-right order). A column's key never changes when it is
        // renamed, so the numbers saved under it stay with it; two columns never share a key.
        $columns = [];
        $taken = [];
        foreach ((array) ($input['columns'] ?? self::CHART_COLUMNS) as $col) {
            if (is_string($col)) {
                $col = ['label' => $col];
            }
            if (! is_array($col)) {
                continue;
            }
            $lbl = mb_substr(trim((string) ($col['label'] ?? $col['key'] ?? '')), 0, 40);
            if ($lbl === '') {
                continue;
            }
            $key = mb_substr(trim((string) ($col['key'] ?? '')), 0, 64) ?: self::slug($lbl);
            $base = $key;
            for ($n = 2; isset($taken[$key]); $n++) {
                $key = "{$base}_{$n}";
            }
            $taken[$key] = true;
            $columns[] = [
                'key' => $key,
                'label' => $lbl,
                'part' => in_array($col['part'] ?? null, ['top', 'bottom', 'both'], true) ? $col['part'] : 'both',
            ];
        }
        if ($columns === []) {
            $columns = self::CHART_COLUMNS;
        }

        $rows = [];
        foreach ((array) ($input['rows'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $size = trim((string) ($row['size'] ?? ''));
            if ($size === '') {
                continue;
            }
            $values = [];
            foreach ((array) ($row['values'] ?? []) as $k => $v) {
                if ($v === null || $v === '') {
                    continue;
                }
                $key = is_int($k) ? ($columns[$k]['key'] ?? "col_{$k}") : (string) $k;
                $values[$key] = is_numeric($v) ? round((float) $v, 2) : mb_substr(trim((string) $v), 0, 50);
            }
            $rows[] = [
                'size' => mb_substr($size, 0, 40),
                'cut' => mb_substr(trim((string) ($row['cut'] ?? 'Unisex')), 0, 40) ?: 'Unisex',
                'values' => $values,
                'notes' => mb_substr(trim((string) ($row['notes'] ?? '')), 0, 200),
            ];
        }

        $enabled = array_values(array_unique(array_filter(array_map(
            fn ($r) => (string) $r['size'],
            $rows
        ))));

        return [
            'unit' => $unit,
            'columns' => $columns,
            'rows' => $rows,
            'enabled_sizes' => $enabled,
            // The shop's own size chart picture(s), shown above the table.
            'images' => array_values(array_filter(array_map(
                fn ($u) => is_string($u) ? mb_substr(trim($u), 0, 2048) : '',
                array_slice((array) ($input['images'] ?? []), 0, 4)
            ))),
            'is_default' => $isDefault,
        ];
    }

    public static function normalizeGuide(array $input, bool $isDefault = false): array
    {
        $base = self::defaultGuide();
        $images = array_values(array_filter(array_map(
            fn ($u) => is_string($u) ? mb_substr(trim($u), 0, 2048) : '',
            array_slice((array) ($input['images'] ?? []), 0, 10)
        )));
        $diagramMode = $input['diagram_mode'] ?? ($images !== [] ? 'both' : 'system');
        if ($images === [] && $diagramMode !== 'system') {
            $diagramMode = 'system';
        }
        $steps = [];
        foreach ((array) ($input['steps'] ?? $base['steps']) as $s) {
            if (! is_array($s)) {
                continue;
            }
            $label = trim((string) ($s['label'] ?? ''));
            $inst = trim((string) ($s['instruction'] ?? ''));
            if ($label === '' || $inst === '') {
                continue;
            }
            $key = trim((string) ($s['key'] ?? '')) ?: self::slug($label);
            $steps[] = [
                'key' => $key,
                'label' => mb_substr($label, 0, 80),
                'area' => in_array($s['area'] ?? null, ['top', 'bottom', 'general'], true) ? $s['area'] : 'general',
                'instruction' => mb_substr($inst, 0, 500),
            ];
        }

        return [
            'title' => mb_substr(trim((string) ($input['title'] ?? $base['title'])) ?: $base['title'], 0, 120),
            'intro' => mb_substr(trim((string) ($input['intro'] ?? $base['intro'])) ?: $base['intro'], 0, 500),
            'fit_tip' => mb_substr(trim((string) ($input['fit_tip'] ?? $base['fit_tip'])) ?: $base['fit_tip'], 0, 500),
            'images' => $images,
            'diagram_mode' => in_array($diagramMode, ['system', 'shop', 'both'], true) ? $diagramMode : $base['diagram_mode'],
            'steps' => $steps ?: $base['steps'],
            'is_default' => $isDefault,
        ];
    }

    private static function slug(string $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($value)), '_') ?: 'col';
    }
}
