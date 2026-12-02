<?php

namespace App\Support;

use App\Models\JobOrder;
use App\Models\Service;
use App\Models\Store;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How many garments of each size an order (or a set of orders) needs, counted from job_order_items only (2026-12-02).
 *
 * The rules, so nothing is counted twice or mixed:
 *  - A line for a two-piece set (garment_part "both") is two pieces: a top (size in standard_size) and a bottom (size in
 *    standard_size_bottom), each `quantity` pieces. Any other line is one piece per unit of its own part.
 *  - Each piece is sized one way: a size from the chart, measurements typed for this order, a saved measurement profile,
 *    measured at the shop, or no size yet. A set can mix them (a chart top and a measured bottom).
 *  - Counts are kept apart by service, part, cut and size. A Men's M is never added to a Ladies' M, a top M never to a
 *    bottom M.
 *  - Sets ordered and physical pieces are shown side by side, never added together. Physical pieces are the lines'
 *    own count (a set is two pieces, anything else one: the existing rule); the size tables count each set's top and
 *    bottom on their own.
 *  - The legacy team list JSON, size_breakdown and the order's quantity are never added on top of these rows.
 */
final class SizeSummary
{
    public const VERSION = 2;

    public const KIND_STANDARD = 'standard';

    public const KIND_TYPED = 'typed';

    public const KIND_SAVED = 'saved';

    public const KIND_SHOP = 'shop';

    public const KIND_MISSING = 'missing';

    /** Size labels that mean "the shop measures this person" (the second is what an older order screen sent). */
    public const SHOP_LABELS = ['Measure at shop', 'To be measured'];

    public const COMPONENT_ORDER = ['top', 'bottom', 'one_piece', 'other'];

    /**
     * Which orders each report category holds, from JobOrder::STATUSES. The first three together are the accepted
     * orders being worked on; the rest are shown as their own cards and never added into that total. Completed,
     * cancelled and rejected orders, repairs and deleted orders are left out.
     */
    public const CATEGORIES = [
        'not_started' => ['confirmed', 'awaiting_materials'],
        'in_production' => ['design', 'pattern_making', 'mass_cutting', 'cutting', 'sewing', 'production'],
        'finishing' => ['qc_ironing', 'quality_check'],
        'pending' => ['pending'],
        'on_hold' => ['on_hold'],
        'fitting' => ['ready_for_fitting'],
        'adjustment' => ['final_adjustments', 'adjustments'],
        'pickup' => ['ready_for_pickup', 'balance_handover'],
    ];

    public const ACCEPTED = ['not_started', 'in_production', 'finishing'];

    /** Statuses of a category name ("accepted" = the three accepted ones together). */
    public static function statusesFor(string $category): array
    {
        if ($category === 'accepted') {
            return array_merge(...array_map(fn ($c) => self::CATEGORIES[$c], self::ACCEPTED));
        }

        return self::CATEGORIES[$category] ?? [];
    }

    /**
     * How one piece is sized, as SQL over a size label, the line's sizing_method and its garment_part. A set line marked
     * "custom" whose label for this piece is a chart size is a mixed set: this piece is from the chart.
     */
    public static function kindSql(string $label, string $method, string $part): string
    {
        $shop = "'".implode("','", self::SHOP_LABELS)."'";

        return "CASE
            WHEN {$label} = 'Custom Fit' THEN 'typed'
            WHEN {$label} IN ({$shop}) THEN 'shop'
            WHEN {$method} = 'saved' THEN 'saved'
            WHEN {$label} IS NOT NULL AND TRIM({$label}) <> '' AND ({$method} = 'standard' OR ({$part} = 'both' AND {$method} = 'custom')) THEN 'standard'
            WHEN {$method} = 'custom' THEN 'typed'
            WHEN {$method} = 'shop' THEN 'shop'
            ELSE 'missing'
        END";
    }

    /** Physical pieces of a line, as SQL: its stored count (a set is two pieces per unit, anything else one). */
    public static function piecesSql(string $alias = 'i'): string
    {
        return "{$alias}.garment_count";
    }

    /** The summary of one order, saved in roster_summary['sizes']. */
    public static function forOrder(JobOrder $job): array
    {
        return self::build(
            fn ($q) => $q->where('i.job_order_id', $job->id),
            $job->store ?? Store::find($job->store_id),
        );
    }

    /**
     * The summary of many orders at once (the shop's Sizes page).
     *
     * @param  Builder|\Illuminate\Database\Eloquent\Builder  $orderIds  a query selecting job_orders.id
     */
    public static function forOrders($orderIds, Store $store): array
    {
        return self::build(fn ($q) => $q->whereIn('i.job_order_id', $orderIds), $store);
    }

    /**
     * Narrows a job_order_items query (alias-free, e.g. a whereHas) to the lines that have a piece of this part, cut,
     * sizing kind and size: the same rules as the summary, so a number on the summary opens exactly its people.
     */
    public static function filterItems($query, ?string $component, ?string $kind, ?string $cut, ?string $size): void
    {
        $cutSql = "COALESCE(NULLIF(TRIM(cut), ''), '')";
        if ($cut !== null) {
            $query->whereRaw("{$cutSql} = ?", [$cut === 'none' ? '' : $cut]);
        }
        if ($component === null && $kind === null && $size === null) {
            return;
        }

        // [part the piece comes from, label column] pairs for the asked part.
        $sources = match ($component) {
            'top' => [['top', 'standard_size'], ['both', 'standard_size']],
            'bottom' => [['bottom', 'standard_size'], ['both', 'standard_size_bottom']],
            null => [['top', 'standard_size'], ['bottom', 'standard_size'], ['one_piece', 'standard_size'], ['other', 'standard_size'], ['both', 'standard_size'], ['both', 'standard_size_bottom']],
            default => [[$component, 'standard_size']],
        };

        $query->where(function ($outer) use ($sources, $kind, $size) {
            foreach ($sources as [$part, $label]) {
                $outer->orWhere(function ($q) use ($part, $label, $kind, $size) {
                    $q->where('garment_part', $part);
                    $kinds = match ($kind) {
                        'measured' => [self::KIND_TYPED, self::KIND_SAVED],
                        null => null,
                        default => [$kind],
                    };
                    if ($kinds !== null) {
                        $placeholders = implode(',', array_fill(0, count($kinds), '?'));
                        $q->whereRaw('('.self::kindSql($label, 'sizing_method', 'garment_part').") IN ({$placeholders})", $kinds);
                    }
                    if ($size !== null) {
                        $q->whereRaw("TRIM({$label}) = ?", [$size]);
                    }
                });
            }
        });
    }

    private static function build(callable $scope, ?Store $store): array
    {
        $pieceRows = function (string $component, string $label, bool $set) use ($scope) {
            $q = DB::table('job_order_items as i')
                ->selectRaw(
                    'i.service_id as service_id, '.($set ? '?' : 'i.garment_part').' as component, i.cut as cut, i.'.$label.' as label, i.sizing_method as method, i.garment_part as part, i.quantity as pieces, i.job_order_id as job_order_id',
                    $set ? [$component] : [],
                )
                ->where($scope);

            return $set ? $q->where('i.garment_part', 'both') : $q->where('i.garment_part', '<>', 'both');
        };
        $pieces = $pieceRows('top', 'standard_size', true)
            ->unionAll($pieceRows('bottom', 'standard_size_bottom', true))
            ->unionAll($pieceRows('', 'standard_size', false));

        $kind = self::kindSql('c.label', 'c.method', 'c.part');
        $classified = DB::query()->fromSub($pieces, 'c')->selectRaw(
            "c.service_id as service_id, c.component as component, COALESCE(NULLIF(TRIM(c.cut), ''), '') as cut, ({$kind}) as kind,
             CASE WHEN ({$kind}) = 'standard' THEN TRIM(c.label) ELSE '' END as size, c.pieces as pieces, c.job_order_id as job_order_id"
        );
        $rows = DB::query()->fromSub($classified, 'k')
            ->selectRaw('k.service_id, k.component, k.cut, k.kind, k.size, SUM(k.pieces) as pieces, COUNT(DISTINCT k.job_order_id) as orders')
            ->groupBy('k.service_id', 'k.component', 'k.cut', 'k.kind', 'k.size')
            ->get();

        $totals = (array) DB::table('job_order_items as i')->where($scope)->selectRaw("
            COUNT(*) as lines,
            COUNT(DISTINCT i.job_order_id) as orders,
            COUNT(DISTINCT i.recipient_id) as people,
            COALESCE(SUM(CASE WHEN i.recipient_id IS NULL THEN 1 ELSE 0 END), 0) as unnamed_lines,
            COALESCE(SUM(CASE WHEN i.sold_as = 'set' THEN i.quantity ELSE 0 END), 0) as sets,
            COALESCE(SUM(CASE WHEN i.sold_as = 'set' THEN 0 ELSE i.quantity END), 0) as single_garments,
            COALESCE(SUM(i.garment_count), 0) as garment_count
        ")->first();

        return self::assemble($rows->map(fn ($r) => (array) $r)->all(), $totals, $store);
    }

    /** How one piece is sized, the same rules as kindSql() (for lines that are not saved yet, like an import preview). */
    public static function kindOf(?string $label, ?string $method, ?string $part): string
    {
        $l = trim((string) $label);

        return match (true) {
            $l === 'Custom Fit' => self::KIND_TYPED,
            in_array($l, self::SHOP_LABELS, true) => self::KIND_SHOP,
            $method === 'saved' => self::KIND_SAVED,
            $l !== '' && ($method === 'standard' || ($part === 'both' && $method === 'custom')) => self::KIND_STANDARD,
            $method === 'custom' => self::KIND_TYPED,
            $method === 'shop' => self::KIND_SHOP,
            default => self::KIND_MISSING,
        };
    }

    /**
     * The same summary from lines that are not saved yet (a spreadsheet being checked). Each line needs garment_part,
     * cut, sizing_method, standard_size, standard_size_bottom, quantity, sold_as and, when it has one, garment_count.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    public static function fromLines(array $lines, ?Service $service, ?Store $store, int $people = 0): array
    {
        $rows = [];
        $add = function (string $component, ?string $cut, string $kind, string $size, int $pieces) use (&$rows, $service) {
            $key = "{$component}|{$cut}|{$kind}|{$size}";
            $rows[$key] ??= ['service_id' => $service?->id, 'component' => $component, 'cut' => (string) $cut, 'kind' => $kind, 'size' => $size, 'pieces' => 0, 'orders' => 1];
            $rows[$key]['pieces'] += $pieces;
        };
        $totals = ['orders' => 1, 'lines' => 0, 'people' => $people, 'unnamed_lines' => 0, 'sets' => 0, 'single_garments' => 0, 'garment_count' => 0];
        foreach ($lines as $line) {
            $part = (string) ($line['garment_part'] ?? 'one_piece');
            $qty = max(1, (int) ($line['quantity'] ?? 1));
            $cut = trim((string) ($line['cut'] ?? ''));
            $method = $line['sizing_method'] ?? null;
            $pieces = $part === 'both'
                ? ['top' => $line['standard_size'] ?? null, 'bottom' => $line['standard_size_bottom'] ?? null]
                : [$part => $line['standard_size'] ?? null];
            foreach ($pieces as $component => $label) {
                $kind = self::kindOf($label, $method, $part);
                $add($component, $cut, $kind, $kind === self::KIND_STANDARD ? trim((string) $label) : '', $qty);
            }
            $totals['lines']++;
            $totals[($line['sold_as'] ?? 'garment') === 'set' ? 'sets' : 'single_garments'] += $qty;
            $totals['garment_count'] += (int) ($line['garment_count'] ?? ($part === 'both' ? 2 * $qty : $qty));
        }

        return self::assemble(array_values($rows), $totals, $store, $service);
    }

    /**
     * Groups [service_id, component, cut, kind, size, pieces] rows into the summary shape the screens show.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $totals
     */
    private static function assemble(array $rows, array $totals, ?Store $store, ?Service $knownService = null): array
    {
        $rows = collect($rows)->map(fn ($r) => (object) $r);
        $services = Service::withTrashed()
            ->whereIn('id', $rows->pluck('service_id')->filter()->unique()->values())
            ->with('sizingResources')
            ->get()
            ->keyBy('id');
        if ($knownService && ! $services->has($knownService->id)) {
            $services->put($knownService->id, $knownService);
        }

        $byService = [];
        $physical = 0;
        foreach ($rows as $r) {
            $physical += (int) $r->pieces;
            $sid = $r->service_id !== null ? (int) $r->service_id : 0;
            $group = &$byService[$sid]['groups'][$r->component.'|'.$r->cut];
            $group ??= [
                'component' => (string) $r->component,
                'cut' => (string) $r->cut,
                'standard' => [],
                'measured' => ['typed' => 0, 'saved' => 0, 'total' => 0],
                'shop' => 0,
                'missing' => 0,
                'total' => 0,
            ];
            $n = (int) $r->pieces;
            match ($r->kind) {
                self::KIND_STANDARD => $group['standard'][(string) $r->size] = ($group['standard'][(string) $r->size] ?? 0) + $n,
                self::KIND_TYPED => $group['measured']['typed'] += $n,
                self::KIND_SAVED => $group['measured']['saved'] += $n,
                self::KIND_SHOP => $group['shop'] += $n,
                default => $group['missing'] += $n,
            };
            if (in_array($r->kind, [self::KIND_TYPED, self::KIND_SAVED], true)) {
                $group['measured']['total'] += $n;
            }
            $group['total'] += $n;
            unset($group);
        }

        $servicesOut = [];
        foreach ($byService as $sid => $data) {
            $service = $sid ? $services->get($sid) : null;
            $chart = $service || $store ? StandardSizeCharts::resolve($store, $service) : null;
            $groups = array_values($data['groups']);
            foreach ($groups as &$g) {
                $chartSizes = $chart && $chart['has_shop_chart'] ? StandardSizeCharts::sizesForCut($chart['standard_size_chart'], $g['cut']) : [];
                $sizes = [];
                // The chart's own order first, then any size an older order has that the chart no longer lists.
                foreach ($chartSizes as $s) {
                    if (isset($g['standard'][$s])) {
                        $sizes[] = ['size' => $s, 'pieces' => $g['standard'][$s], 'on_chart' => true];
                    }
                }
                $off = array_diff(array_keys($g['standard']), $chartSizes);
                sort($off, SORT_NATURAL | SORT_FLAG_CASE);
                foreach ($off as $s) {
                    $sizes[] = ['size' => (string) $s, 'pieces' => $g['standard'][$s], 'on_chart' => false];
                }
                $g['standard'] = ['sizes' => $sizes, 'total' => array_sum(array_column($sizes, 'pieces'))];
            }
            unset($g);
            usort($groups, fn ($a, $b) => [self::componentRank($a['component']), self::cutRank($a['cut']), $a['cut']]
                <=> [self::componentRank($b['component']), self::cutRank($b['cut']), $b['cut']]);

            $servicesOut[] = [
                'service_id' => $sid ?: null,
                'service_name' => $service?->name ?? 'Other',
                'has_chart' => (bool) ($chart['has_shop_chart'] ?? false),
                'groups' => $groups,
            ];
        }
        usort($servicesOut, fn ($a, $b) => strcasecmp($a['service_name'], $b['service_name']));


        return [
            'version' => self::VERSION,
            'services' => $servicesOut,
            'totals' => [
                'orders' => (int) ($totals['orders'] ?? 0),
                'lines' => (int) ($totals['lines'] ?? 0),
                'people' => (int) ($totals['people'] ?? 0),
                'unnamed_lines' => (int) ($totals['unnamed_lines'] ?? 0),
                'sets' => (int) ($totals['sets'] ?? 0),
                'single_garments' => (int) ($totals['single_garments'] ?? 0),
                'physical_pieces' => (int) ($totals['garment_count'] ?? 0),
                // Pieces in the size tables: a set's top and bottom each counted.
                'sized_pieces' => $physical,
            ],
        ];
    }

    private static function componentRank(string $component): int
    {
        $i = array_search($component, self::COMPONENT_ORDER, true);

        return $i === false ? count(self::COMPONENT_ORDER) : $i;
    }

    private static function cutRank(string $cut): int
    {
        if ($cut === '') {
            return 99;
        }
        $i = array_search(StandardSizeCharts::canonicalCut($cut), StandardSizeCharts::CUTS, true);

        return $i === false ? 50 : $i;
    }
}
