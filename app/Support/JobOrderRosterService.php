<?php

namespace App\Support;

use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\JobOrderRecipient;
use App\Models\Measurement;
use App\Models\Service;
use App\Models\ServicePricing;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Unified backend domain service for multi-garment individual orders, group/bulk recipient rosters,
 * measurement profile snapshots, component-rule enforcement, and fast SQL summary matrices.
 */
final class JobOrderRosterService
{
    /**
     * Resolves input payloads (`items[]`, `recipients[]`, legacy `roster[]` / `team_roster[]`) into
     * normalized recipients + garment line items without duplicating measurement profiles.
     *
     * @return array{
     *   recipients: array<int, array<string, mixed>>,
     *   items: array<int, array<string, mixed>>,
     *   legacy_roster: array<int, array<string, mixed>>,
     *   is_bulk: bool,
     *   errors: array<string, array<int, string>>,
     *   error_message: ?string
     * }
     */
    public static function prepare(
        ?Service $service,
        Store $store,
        ?int $customerId,
        array $input,
        ?ServicePricing $defaultOption = null,
        string $source = 'customer',
        bool $saveProfiles = true,
        bool $enforceCustomerOwnership = true,
    ): array {
        $pricings = $service ? $service->pricing()->get()->keyBy('id') : collect();
        $partPricings = $pricings->whereIn('covers', ServicePricing::COVERS);
        $perPerson = $partPricings->count() > 1;
        $measConfig = $service ? MeasurementTemplates::forService($service) : ['profile' => 'none', 'fields' => [], 'sizing' => ['custom'], 'sleeve_styles' => []];
        $unit = ($input['unit'] ?? $input['roster_unit'] ?? ($store->default_measurement_unit ?: 'in')) === 'cm' ? 'cm' : 'in';

        $rawRecipients = $input['recipients'] ?? null;
        $rawFlatRoster = $input['roster'] ?? ($input['team_roster'] ?? null);
        $rawItems = $input['items'] ?? null;

        $isBulk = is_array($rawRecipients) || is_array($rawFlatRoster);
        $recipientsData = [];
        $itemsData = [];

        if (is_array($rawRecipients)) {
            foreach ($rawRecipients as $idx => $rec) {
                if (! is_array($rec)) {
                    continue;
                }
                $name = trim((string) ($rec['name'] ?? $rec['player_name'] ?? ''));
                if ($name === '') {
                    return self::fail("recipients.{$idx}.name", 'Every recipient needs a name.');
                }
                $recItems = is_array($rec['items'] ?? null) ? $rec['items'] : [$rec];
                if ($recItems === []) {
                    return self::fail("recipients.{$idx}.items", "{$name} must have at least one garment (Top, Bottom, or Set).");
                }

                $recIndex = count($recipientsData);
                $recipientsData[] = [
                    'sort_order' => $idx,
                    'name' => mb_substr($name, 0, 255),
                    'gender' => in_array($rec['gender'] ?? null, ['male', 'female', 'unisex'], true) ? $rec['gender'] : null,
                    'cut' => self::cleanCut($rec['cut'] ?? null),
                    'extra' => self::extractExtraFields($rec),
                    'completed' => (bool) ($rec['completed'] ?? false),
                ];

                foreach ($recItems as $lineIdx => $rawLine) {
                    if (! is_array($rawLine)) {
                        continue;
                    }
                    $itemsData[] = self::normalizeLine($rawLine, [
                        'recipient_idx' => $recIndex,
                        'recipient_name' => $name,
                        'default_cut' => self::cleanCut($rec['cut'] ?? null),
                        'sort_order' => $lineIdx,
                        'pricings' => $pricings,
                        'part_pricings' => $partPricings,
                        'per_person' => $perPerson,
                        'default_option' => $defaultOption,
                        'service' => $service,
                        'meas_config' => $measConfig,
                    ]);
                }
            }
        } elseif (is_array($rawFlatRoster)) {
            foreach ($rawFlatRoster as $idx => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $name = trim((string) ($row['name'] ?? $row['player_name'] ?? '')) ?: 'Person '.($idx + 1);
                $recIndex = count($recipientsData);
                $recipientsData[] = [
                    'sort_order' => $idx,
                    'name' => mb_substr($name, 0, 255),
                    'gender' => in_array($row['gender'] ?? null, ['male', 'female', 'unisex'], true) ? $row['gender'] : null,
                    'cut' => self::cleanCut($row['cut'] ?? null),
                    'extra' => self::extractExtraFields($row),
                    'completed' => (bool) ($row['completed'] ?? false),
                ];

                $itemsData[] = self::normalizeLine($row, [
                    'recipient_idx' => $recIndex,
                    'recipient_name' => $name,
                    'default_cut' => self::cleanCut($row['cut'] ?? null),
                    'sort_order' => 0,
                    'pricings' => $pricings,
                    'part_pricings' => $partPricings,
                    'per_person' => $perPerson,
                    'default_option' => $defaultOption,
                    'service' => $service,
                    'meas_config' => $measConfig,
                ]);
            }
        } elseif (is_array($rawItems) && $rawItems !== []) {
            $byWearer = [];
            foreach ($rawItems as $lineIdx => $rawLine) {
                if (! is_array($rawLine)) {
                    continue;
                }
                $wearerName = trim((string) ($rawLine['wearer_name'] ?? $rawLine['recipient_name'] ?? ($input['wearer_name'] ?? '')));
                $recIdx = null;
                if ($wearerName !== '') {
                    $key = mb_strtolower($wearerName);
                    if (! array_key_exists($key, $byWearer)) {
                        $byWearer[$key] = count($recipientsData);
                        $recipientsData[] = [
                            'sort_order' => count($recipientsData),
                            'name' => mb_substr($wearerName, 0, 255),
                            'gender' => in_array($rawLine['gender'] ?? null, ['male', 'female', 'unisex'], true) ? $rawLine['gender'] : null,
                            'cut' => self::cleanCut($rawLine['cut'] ?? null),
                            'extra' => self::extractExtraFields($rawLine),
                            'completed' => false,
                        ];
                    }
                    $recIdx = $byWearer[$key];
                }

                $itemsData[] = self::normalizeLine($rawLine, [
                    'recipient_idx' => $recIdx,
                    'recipient_name' => $wearerName,
                    'default_cut' => self::cleanCut($rawLine['cut'] ?? null),
                    'sort_order' => $lineIdx,
                    'pricings' => $pricings,
                    'part_pricings' => $partPricings,
                    'per_person' => $perPerson,
                    'default_option' => $defaultOption,
                    'service' => $service,
                    'meas_config' => $measConfig,
                ]);
            }
        }

        if ($isBulk && $recipientsData === []) {
            return self::fail('recipients', 'Add at least one recipient and garment before submitting.');
        }

        // Every chart size must be on the service's chart for that person's cut (one rule for every way in).
        if ($problem = self::sizeProblem($service, $store, $itemsData)) {
            return self::fail($problem[0], $problem[1]);
        }

        // Validate referenced measurement IDs in one batch query.
        $measurementIds = array_values(array_unique(array_filter(array_map(
            fn ($item) => $item['measurement_id'] ?? null,
            $itemsData
        ))));
        $measurementsById = collect();
        if ($measurementIds !== []) {
            $query = Measurement::where('store_id', $store->id)->whereIn('id', $measurementIds);
            if ($enforceCustomerOwnership && $customerId !== null) {
                $query->where('customer_id', $customerId);
            }
            $measurementsById = $query->get()->keyBy('id');

            foreach ($itemsData as $i => $item) {
                $mid = $item['measurement_id'] ?? null;
                if ($mid !== null && ! $measurementsById->has($mid)) {
                    return self::fail("items.{$i}.measurement_id", 'Chosen measurement profile is not available for this account.');
                }
            }
        }

        // Validate per-item service option ownership + resolve frozen measurement snapshots cleanly.
        $garmentLabel = $service ? ucfirst($service->name) : 'Custom';
        foreach ($itemsData as $i => $item) {
            if (! empty($item['invalid_pricing'])) {
                return self::fail("items.{$i}.pricing_id", 'That option is not offered by this service.');
            }
            if ((int) $item['quantity'] < 1) {
                return self::fail("items.{$i}.quantity", 'Quantity must be at least 1.');
            }

            $mid = $item['measurement_id'];
            if ($mid && $measurementsById->has($mid)) {
                /** @var Measurement $m */
                $m = $measurementsById->get($mid);
                $itemsData[$i]['measurement_snapshot'] = JobOrderItem::snapshotFromMeasurement($m);
                if (! in_array($item['sizing_method'], [JobOrderItem::SIZING_SAVED, JobOrderItem::SIZING_CUSTOM], true)) {
                    $itemsData[$i]['sizing_method'] = JobOrderItem::SIZING_SAVED;
                }
            } elseif (! empty($item['inline_metrics'])) {
                $metrics = $item['inline_metrics'];
                $itemUnit = ($metrics['unit'] ?? $unit) === 'cm' ? 'cm' : 'in';
                $garmentAttr = match ($item['garment_part']) {
                    JobOrderItem::PART_TOP => 'top',
                    JobOrderItem::PART_BOTTOM => 'bottom',
                    JobOrderItem::PART_BOTH => 'full_set',
                    default => 'one_piece',
                };
                $cleanMetrics = array_filter($metrics, fn ($v, $k) => $k !== 'unit' && $v !== null && trim((string) $v) !== '', ARRAY_FILTER_USE_BOTH);
                $who = trim((string) ($item['recipient_name'] ?? ''));

                $snapshot = [
                    'measurement_id' => null,
                    'profile_name' => $who !== '' ? "{$who} — {$garmentLabel} Profile" : "{$garmentLabel} Profile",
                    'version' => 1,
                    'unit' => $itemUnit,
                    'metrics' => $cleanMetrics + ['unit' => $itemUnit, 'garment' => $garmentAttr],
                    'photo_urls' => [],
                    'notes' => null,
                    'captured_at' => now()->toIso8601String(),
                ];

                if ($saveProfiles && $customerId !== null && $cleanMetrics !== []) {
                    $profileName = $snapshot['profile_name'];
                    $saved = JobMeasurementSync::saveProfile(
                        $store,
                        $customerId,
                        $profileName,
                        $cleanMetrics + ['unit' => $itemUnit, 'garment' => $garmentAttr],
                        [],
                        $source,
                        $service ? "Saved with {$service->name}" : 'Saved with order'
                    );
                    $itemsData[$i]['measurement_id'] = $saved->id;
                    $snapshot = JobOrderItem::snapshotFromMeasurement($saved);
                    // The person's body numbers also go to their one "Body measurements" profile.
                    JobMeasurementSync::updateBodyProfile($store, $customerId, $who, $cleanMetrics, $itemUnit, $source, $service ? "Updated with {$service->name}" : 'Updated with an order');
                }

                $itemsData[$i]['measurement_snapshot'] = $snapshot;
                $itemsData[$i]['sizing_method'] = JobOrderItem::SIZING_CUSTOM;
            }
            unset($itemsData[$i]['inline_metrics'], $itemsData[$i]['invalid_pricing'], $itemsData[$i]['recipient_name']);
        }

        // Build legacy projection for small bulk orders (<= 100 recipients) so legacy cards/tests remain backwards-compatible.
        $legacyRoster = [];
        if ($isBulk && count($recipientsData) <= 100) {
            $itemsByRecipient = [];
            foreach ($itemsData as $it) {
                $rIdx = $it['recipient_idx'];
                if ($rIdx !== null) {
                    $itemsByRecipient[$rIdx][] = $it;
                }
            }
            foreach ($recipientsData as $rIdx => $r) {
                $first = $itemsByRecipient[$rIdx][0] ?? null;
                if (! $first) {
                    continue;
                }
                $extra = (array) ($r['extra'] ?? []);
                $row = array_merge($extra, [
                    'name' => $r['name'],
                    'gender' => $r['gender'],
                    'cut' => $r['cut'],
                    'qty' => (int) ($first['quantity'] ?? 1),
                    'measure_area' => $first['garment_part'] === 'both' ? 'both' : ($first['garment_part'] === 'top' || $first['garment_part'] === 'bottom' ? $first['garment_part'] : null),
                    'pricing_id' => $first['service_pricing_id'],
                    'option' => $first['option_label'],
                    'sold_as' => $first['sold_as'],
                    'size' => $first['standard_size'] ?: ($first['sizing_method'] === 'custom' ? JobOrder::CUSTOM_SIZE : ($first['sizing_method'] === 'shop' ? JobOrder::SHOP_SIZED : 'M')),
                    'bottom_size' => $first['standard_size_bottom'],
                    'measurement_id' => $first['measurement_id'],
                    'completed' => (bool) ($r['completed'] ?? false),
                ]);
                if (! empty($first['measurement_snapshot']['metrics'])) {
                    $metrics = $first['measurement_snapshot']['metrics'];
                    $formatted = [];
                    foreach ($metrics as $mk => $mv) {
                        if (! in_array($mk, ['unit', 'garment'], true) && $mv !== '' && $mv !== null) {
                            $formatted[] = "{$mk}: {$mv}";
                        }
                    }
                    if ($formatted !== []) {
                        $row['fit'] = implode(' · ', $formatted);
                    }
                }
                $legacyRoster[] = array_filter($row, fn ($v) => $v !== null);
            }
        }

        return [
            'recipients' => $recipientsData,
            'items' => $itemsData,
            'legacy_roster' => $legacyRoster,
            'is_bulk' => $isBulk,
            'errors' => [],
            'error_message' => null,
        ];
    }

    /**
     * Persists normalized recipients and items inside a transaction in chunks of 250,
     * then updates the job's cached `roster_summary` + `uses_normalized_items`.
     */
    public static function persist(
        JobOrder $job,
        Store $store,
        ?Service $service,
        array $normalized,
        bool $replaceExisting = true,
    ): array {
        $recipients = (array) ($normalized['recipients'] ?? []);
        $items = (array) ($normalized['items'] ?? []);

        if ($recipients === [] && $items === []) {
            return [];
        }

        DB::transaction(function () use ($job, $store, $service, $recipients, $items, $replaceExisting) {
            if ($replaceExisting) {
                DB::table('job_order_items')->where('job_order_id', $job->id)->delete();
                DB::table('job_order_recipients')->where('job_order_id', $job->id)->delete();
            }

            $now = now();
            $recipientIdByIdx = [];

            if ($recipients !== []) {
                $recInsert = [];
                foreach ($recipients as $idx => $rec) {
                    $recInsert[] = [
                        'job_order_id' => $job->id,
                        'store_id' => $store->id,
                        'sort_order' => (int) ($rec['sort_order'] ?? $idx),
                        'name' => $rec['name'],
                        'gender' => $rec['gender'] ?? null,
                        'cut' => $rec['cut'] ?? null,
                        'extra' => ! empty($rec['extra']) ? json_encode($rec['extra']) : null,
                        'completed' => (bool) ($rec['completed'] ?? false),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                foreach (array_chunk($recInsert, 250) as $chunk) {
                    DB::table('job_order_recipients')->insert($chunk);
                }

                $persistedRecs = DB::table('job_order_recipients')
                    ->where('job_order_id', $job->id)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get(['id', 'sort_order']);
                foreach ($persistedRecs as $row) {
                    $recipientIdByIdx[(int) $row->sort_order] = (int) $row->id;
                }
            }

            $itemInsert = [];
            foreach ($items as $idx => $item) {
                $recSort = $item['recipient_idx'] ?? null;
                $recId = $recSort !== null ? ($recipientIdByIdx[$recSort] ?? null) : null;
                $itemInsert[] = [
                    'job_order_id' => $job->id,
                    'store_id' => $store->id,
                    'recipient_id' => $recId,
                    'service_id' => $item['service_id'] ?? $service?->id,
                    'service_pricing_id' => $item['service_pricing_id'] ?? null,
                    'measurement_id' => $item['measurement_id'] ?? null,
                    'garment_part' => $item['garment_part'] ?? JobOrderItem::PART_ONE_PIECE,
                    'option_label' => $item['option_label'] ?? null,
                    'sold_as' => $item['sold_as'] ?? 'garment',
                    'garments_per_unit' => (int) ($item['garments_per_unit'] ?? 1),
                    'cut' => $item['cut'] ?? null,
                    'sizing_method' => $item['sizing_method'] ?? JobOrderItem::SIZING_STANDARD,
                    'standard_size' => $item['standard_size'] ?? null,
                    'standard_size_bottom' => $item['standard_size_bottom'] ?? null,
                    'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
                    'garment_count' => max(1, (int) ($item['garment_count'] ?? 1)),
                    'unit_price' => (float) ($item['unit_price'] ?? 0),
                    'add_on_total' => (float) ($item['add_on_total'] ?? 0),
                    'line_total' => (float) ($item['line_total'] ?? 0),
                    'measurement_snapshot' => ! empty($item['measurement_snapshot']) ? json_encode($item['measurement_snapshot']) : null,
                    'sleeve_style' => $item['sleeve_style'] ?? null,
                    'notes' => $item['notes'] ?? null,
                    'completed_qty' => (int) ($item['completed_qty'] ?? 0),
                    'sort_order' => (int) ($item['sort_order'] ?? $idx),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($itemInsert, 250) as $chunk) {
                DB::table('job_order_items')->insert($chunk);
            }
        });

        return self::recomputeOrderSummary($job);
    }

    /** Computes SQL aggregates over job_order_recipients & job_order_items (fast for 1,500+ rows). */
    public static function recomputeOrderSummary(JobOrder $job): array
    {
        $recipientsCount = (int) JobOrderRecipient::where('job_order_id', $job->id)->count();
        $completedRecipients = (int) JobOrderRecipient::where('job_order_id', $job->id)->where('completed', true)->count();

        $totals = DB::table('job_order_items')
            ->where('job_order_id', $job->id)
            ->selectRaw('
                COUNT(*) as items_count,
                COALESCE(SUM(quantity), 0) as ordered_quantity,
                COALESCE(SUM(garment_count), 0) as garment_count,
                COALESCE(SUM(completed_qty), 0) as completed_qty,
                COALESCE(SUM(CASE WHEN sizing_method = ? THEN garment_count ELSE 0 END), 0) as custom_fit_count,
                COALESCE(SUM(CASE WHEN sizing_method = ? THEN garment_count ELSE 0 END), 0) as standard_count,
                COALESCE(SUM(CASE WHEN sizing_method = ? THEN garment_count ELSE 0 END), 0) as saved_count,
                COALESCE(SUM(CASE WHEN sizing_method = ? THEN garment_count ELSE 0 END), 0) as shop_count
            ', [
                JobOrderItem::SIZING_CUSTOM,
                JobOrderItem::SIZING_STANDARD,
                JobOrderItem::SIZING_SAVED,
                JobOrderItem::SIZING_SHOP,
            ])
            ->first();

        $sizeRows = DB::table('job_order_items')
            ->where('job_order_id', $job->id)
            ->selectRaw('COALESCE(standard_size, ?) as size_key, SUM(quantity) as units, SUM(garment_count) as garments', ['Custom Fit'])
            ->groupBy('size_key')
            ->get();
        $sizeBreakdown = [];
        foreach ($sizeRows as $r) {
            if ($r->size_key !== '') {
                $sizeBreakdown[$r->size_key] = (int) $r->units;
            }
        }

        $partRows = DB::table('job_order_items')
            ->where('job_order_id', $job->id)
            ->selectRaw('garment_part, SUM(quantity) as units, SUM(garment_count) as garments')
            ->groupBy('garment_part')
            ->get();
        $partBreakdown = [];
        foreach ($partRows as $r) {
            $partBreakdown[$r->garment_part] = [
                'units' => (int) $r->units,
                'garments' => (int) $r->garments,
            ];
        }

        $cutRows = DB::table('job_order_items')
            ->where('job_order_id', $job->id)
            ->selectRaw('COALESCE(cut, ?) as cut_key, SUM(garment_count) as garments', ['Unisex'])
            ->groupBy('cut_key')
            ->get();
        $cutBreakdown = [];
        foreach ($cutRows as $r) {
            $cutBreakdown[$r->cut_key] = (int) $r->garments;
        }

        $summary = [
            'recipients_count' => $recipientsCount,
            'completed_recipients_count' => $completedRecipients,
            'items_count' => (int) ($totals->items_count ?? 0),
            'ordered_quantity' => (int) ($totals->ordered_quantity ?? 0),
            'garment_count' => (int) ($totals->garment_count ?? 0),
            'completed_qty' => (int) ($totals->completed_qty ?? 0),
            'custom_fit_count' => (int) ($totals->custom_fit_count ?? 0),
            'standard_count' => (int) ($totals->standard_count ?? 0),
            'saved_count' => (int) ($totals->saved_count ?? 0),
            'shop_count' => (int) ($totals->shop_count ?? 0),
            // Older flat counts, kept for screens that still read them. They mix cuts and parts; the counts to work
            // from are in `sizes` (SizeSummary: per service, part, cut and size, chart sizes apart from measured ones).
            'size_breakdown' => $sizeBreakdown,
            'part_breakdown' => $partBreakdown,
            'cut_breakdown' => $cutBreakdown,
            'version' => SizeSummary::VERSION,
            'sizes' => SizeSummary::forOrder($job),
        ];
        if (self::isItemizedSingle($job)) {
            $summary['itemized_single'] = true;
        }

        $customData = (array) ($job->custom_order_data ?? []);
        if ($recipientsCount > 0) {
            $customData['people_count'] = $recipientsCount;
            $customData['size_breakdown'] = $sizeBreakdown;
        }

        $job->forceFill([
            'uses_normalized_items' => ($totals->items_count ?? 0) > 0,
            'roster_summary' => $summary,
            'custom_order_data' => $customData,
        ])->saveQuietly();

        return $summary;
    }

    /**
     * One line for an order made for one person (2026-12-02), so the size counts include every order, not only group
     * and multi-garment ones. It is built from what the order already holds: what it covers (measure_area), the cut,
     * how the person was sized (measurement_source) and the size the order screen wrote ("M", or "M / L" for a top and
     * a bottom), or the linked measurement profile. Nothing is guessed: a set's bottom with no size stays without one,
     * and shows as "size missing".
     *
     * The order is marked `itemized_single` (in roster_summary), so the screens and checks made for one-person orders keep working as
     * before (readiness, the order page, the measurement profile sync). Called again after the order is edited; it
     * replaces its own line. Orders with people, several lines, or a repair are left alone.
     */
    public static function itemizeSingleOrder(JobOrder $job, Store $store): void
    {
        $job->refresh();
        $data = (array) ($job->custom_order_data ?? []);
        $service = $job->service;
        if (! $service || $job->isRepairOnly()) {
            return;
        }
        $mine = self::isItemizedSingle($job);
        if (! $mine && ($job->orderItems()->exists() || $job->recipients()->exists())) {
            return;
        }
        if (! empty($data['team_roster']) || ($data['order_mode'] ?? null) === 'bulk' || (int) ($data['people_count'] ?? 0) > 0) {
            return;
        }

        // What the order covers: what it says, else what its option covers, else what the shop set the service to
        // measure. A service the shop never set up is one garment (its measuring is only a guess, never a count).
        $option = ! empty($data['option']) ? $service->pricing()->where('label', $data['option'])->first() : null;
        $saved = is_array($service->measurement_config) ? MeasurementTemplates::normalize($service->measurement_config) : null;
        $area = $data['measure_area'] ?? ($data['option_covers'] ?? $option?->covers);
        $part = in_array($area, ServicePricing::COVERS, true) ? $area : match ($saved['profile'] ?? 'none') {
            'top' => JobOrderItem::PART_TOP,
            'bottom' => JobOrderItem::PART_BOTTOM,
            'top_bottom' => JobOrderItem::PART_BOTH,
            default => JobOrderItem::PART_ONE_PIECE,
        };

        $source = $data['measurement_source'] ?? null;
        $standard = trim((string) ($data['standard_size'] ?? ''));
        $top = $standard;
        $bottom = null;
        if ($part === JobOrderItem::PART_BOTH) {
            // The order screen writes a top and bottom size as "M / L"; one size alone is the top's.
            $pieces = array_map('trim', explode(' / ', $standard));
            $top = $pieces[0] ?? '';
            $bottom = count($pieces) === 2 ? $pieces[1] : null;
        }
        $measurement = $job->measurement_id ? Measurement::where('store_id', $store->id)->find($job->measurement_id) : null;

        [$method, $top, $bottom] = match (true) {
            $source === 'standard' || ($source === null && $standard !== '') => [JobOrderItem::SIZING_STANDARD, $top ?: null, $bottom],
            $source === 'own' => [JobOrderItem::SIZING_CUSTOM, JobOrder::CUSTOM_SIZE, $part === JobOrderItem::PART_BOTH ? JobOrder::CUSTOM_SIZE : null],
            $measurement !== null => [JobOrderItem::SIZING_SAVED, null, null],
            default => [JobOrderItem::SIZING_SHOP, JobOrder::SHOP_SIZED, $part === JobOrderItem::PART_BOTH ? JobOrder::SHOP_SIZED : null],
        };

        $snapshot = null;
        if ($measurement) {
            $snapshot = JobOrderItem::snapshotFromMeasurement($measurement);
        } elseif ($method === JobOrderItem::SIZING_CUSTOM && is_array($data['individual_measurements'] ?? null)) {
            $metrics = array_filter($data['individual_measurements'], fn ($v) => $v !== null && trim((string) $v) !== '');
            $snapshot = ['measurement_id' => null, 'profile_name' => trim((string) ($data['wearer_name'] ?? '')) ?: null, 'version' => 1,
                'unit' => (string) ($metrics['unit'] ?? 'in'), 'metrics' => $metrics, 'photo_urls' => [], 'notes' => null, 'captured_at' => now()->toIso8601String()];
        }

        $qty = max(1, (int) $job->quantity);
        // A set is two pieces (the order's own option snapshot decides, as JobOrder::garmentsPerUnit() does).
        $soldAs = ($data['option_sold_as'] ?? $option?->sold_as) === 'set' ? 'set' : 'garment';
        $item = [
            'recipient_idx' => null,
            'service_id' => $service->id,
            'service_pricing_id' => $option?->id,
            'measurement_id' => $measurement?->id,
            'garment_part' => $part,
            'option_label' => $option?->label ?? ($data['option'] ?? null),
            'sold_as' => $soldAs,
            'garments_per_unit' => $soldAs === 'set' ? 2 : 1,
            'cut' => StandardSizeCharts::canonicalCut($data['cut'] ?? null) ?? self::cleanCut($data['cut'] ?? null),
            'sizing_method' => $method,
            'standard_size' => $top !== null && $top !== '' ? mb_substr($top, 0, 50) : null,
            'standard_size_bottom' => $bottom !== null && $bottom !== '' ? mb_substr($bottom, 0, 50) : null,
            'quantity' => $qty,
            'garment_count' => $qty * ($soldAs === 'set' ? 2 : 1),
            'unit_price' => round($unit = (float) ($option?->amount ?? $service->effective_price ?? 0), 2),
            'line_total' => round($unit * $qty, 2),
            'measurement_snapshot' => $snapshot,
            'sleeve_style' => isset($data['sleeve_style']) ? mb_substr((string) $data['sleeve_style'], 0, 40) : null,
            'sort_order' => 0,
        ];

        // The marker lives in the line summary (not in the order's own details) and survives every recount.
        $job->forceFill(['roster_summary' => array_merge((array) ($job->roster_summary ?? []), ['itemized_single' => true])])->saveQuietly();
        // Keeps what the chart size measured, when it is on the chart (an older off-chart size is kept as it is).
        $lines = [$item];
        self::sizeProblem($service, $store, $lines);
        self::persist($job, $store, $service, ['recipients' => [], 'items' => $lines], true);
    }

    /** Whether the order's only line was made by itemizeSingleOrder() (a one-person order). */
    public static function isItemizedSingle(JobOrder $job): bool
    {
        return ! empty(($job->roster_summary ?? [])['itemized_single']);
    }

    /** Computes pricing breakdown and authoritative total for prepared items. */
    public static function priceSummary(Service $service, array $items, int $addonPerUnit = 0, ?ServicePricing $defaultOption = null): array
    {
        $pricings = $service->pricing()->get()->keyBy('id');
        $fallbackUnit = $defaultOption ? (float) $defaultOption->amount : (float) $service->effective_price;
        $subtotal = 0.0;
        $orderedUnits = 0;
        $garmentCount = 0;
        $byLabel = [];

        foreach ($items as $item) {
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $perUnit = max(1, (int) ($item['garments_per_unit'] ?? 1));
            $pricing = ! empty($item['service_pricing_id']) ? $pricings->get((int) $item['service_pricing_id']) : $defaultOption;
            $unitPrice = $pricing ? (float) $pricing->amount : $fallbackUnit;
            $label = $item['option_label'] ?: ($pricing?->label ?: ucfirst(str_replace('_', ' ', (string) ($item['garment_part'] ?? 'Item'))));

            $lineTotal = ($unitPrice + $addonPerUnit) * $qty;
            $subtotal += $lineTotal;
            $orderedUnits += $qty;
            $garmentCount += $qty * $perUnit;

            if (! isset($byLabel[$label])) {
                $byLabel[$label] = ['label' => $label, 'unit' => round($unitPrice + $addonPerUnit, 2), 'qty' => 0, 'garments' => 0];
            }
            $byLabel[$label]['qty'] += $qty;
            $byLabel[$label]['garments'] += $qty * $perUnit;
        }

        return [
            'subtotal' => round($subtotal, 2),
            'ordered_quantity' => $orderedUnits,
            'garment_count' => $garmentCount,
            'price_lines' => array_values($byLabel),
        ];
    }

    private static function normalizeLine(array $raw, array $ctx): array
    {
        /** @var \Illuminate\Support\Collection $pricings */
        $pricings = $ctx['pricings'];
        /** @var \Illuminate\Support\Collection $partPricings */
        $partPricings = $ctx['part_pricings'];
        $perPerson = (bool) $ctx['per_person'];
        /** @var ?ServicePricing $defaultOption */
        $defaultOption = $ctx['default_option'];
        /** @var ?Service $service */
        $service = $ctx['service'];

        $requestedPricingId = isset($raw['pricing_id']) && $raw['pricing_id'] !== '' ? (int) $raw['pricing_id'] : null;
        if (isset($raw['service_pricing_id']) && $raw['service_pricing_id'] !== '') {
            $requestedPricingId = (int) $raw['service_pricing_id'];
        }
        $invalidPricing = false;
        $option = null;
        if ($requestedPricingId !== null) {
            $option = $pricings->get($requestedPricingId);
            if (! $option) {
                $invalidPricing = true;
            }
        }

        $requestedPart = $raw['garment_part'] ?? $raw['measure_area'] ?? null;
        if (! $option && $perPerson && in_array($requestedPart, ServicePricing::COVERS, true)) {
            $option = ($defaultOption && $defaultOption->covers === $requestedPart)
                ? $defaultOption
                : $partPricings->firstWhere('covers', $requestedPart);
        }
        $option ??= $defaultOption;

        $part = in_array($requestedPart, JobOrderItem::PARTS, true) ? $requestedPart : null;
        if ($option && in_array($option->covers, ServicePricing::COVERS, true)) {
            $part = $option->covers;
        }
        if ($part === null) {
            $profile = $ctx['meas_config']['profile'] ?? 'one_piece';
            $part = match ($profile) {
                'top' => JobOrderItem::PART_TOP,
                'bottom' => JobOrderItem::PART_BOTTOM,
                'top_bottom' => JobOrderItem::PART_BOTH,
                default => JobOrderItem::PART_ONE_PIECE,
            };
        }

        $soldAs = $option?->sold_as ?? (in_array($raw['sold_as'] ?? null, ServicePricing::SOLD_AS, true) ? $raw['sold_as'] : null);
        if (! $soldAs) {
            $soldAs = $part === JobOrderItem::PART_BOTH ? 'set' : 'garment';
        }
        // A set is two pieces, anything else one (the existing rule, kept as decided 2026-12-02).
        $garmentsPerUnit = $soldAs === 'set' ? 2 : 1;

        $qty = max(1, (int) ($raw['quantity'] ?? $raw['qty'] ?? 1));
        $stdSize = self::cleanSizeLabel($raw['standard_size'] ?? $raw['size'] ?? $raw['top_size'] ?? '');
        $stdBottom = self::cleanSizeLabel($raw['standard_size_bottom'] ?? $raw['bottom_size'] ?? '');

        $metrics = [];
        if (is_array($raw['metrics'] ?? null)) {
            $metrics = $raw['metrics'];
        } elseif (is_array($raw['fit_metrics'] ?? null)) {
            $metrics = $raw['fit_metrics'];
        }
        if (isset($raw['unit']) && is_string($raw['unit']) && ! isset($metrics['unit'])) {
            $metrics['unit'] = $raw['unit'];
        }

        $measurementId = isset($raw['measurement_id']) && $raw['measurement_id'] !== '' ? (int) $raw['measurement_id'] : null;

        $sizingMethod = in_array($raw['sizing_method'] ?? null, JobOrderItem::SIZING_METHODS, true)
            ? $raw['sizing_method']
            : null;
        if ($sizingMethod === null) {
            if ($measurementId !== null) {
                $sizingMethod = JobOrderItem::SIZING_SAVED;
            } elseif ($stdSize === JobOrder::CUSTOM_SIZE || $stdBottom === JobOrder::CUSTOM_SIZE || self::hasNonUnitMetric($metrics)) {
                $sizingMethod = JobOrderItem::SIZING_CUSTOM;
            } elseif ($stdSize === JobOrder::SHOP_SIZED || $stdBottom === JobOrder::SHOP_SIZED) {
                $sizingMethod = JobOrderItem::SIZING_SHOP;
            } else {
                $sizingMethod = JobOrderItem::SIZING_STANDARD;
            }
        }

        $unitPrice = $option ? (float) $option->amount : ($service ? (float) $service->effective_price : 0.0);

        // A set measured (or measured at the shop) as a whole says so for both pieces, so the bottom is never left
        // without a size and counted as "no size yet".
        if ($part === JobOrderItem::PART_BOTH && $stdBottom === '') {
            if ($sizingMethod === JobOrderItem::SIZING_CUSTOM && ($stdSize === '' || $stdSize === JobOrder::CUSTOM_SIZE)) {
                $stdBottom = JobOrder::CUSTOM_SIZE;
            } elseif ($sizingMethod === JobOrderItem::SIZING_SHOP && ($stdSize === '' || $stdSize === JobOrder::SHOP_SIZED)) {
                $stdBottom = JobOrder::SHOP_SIZED;
            }
        }

        return [
            'recipient_idx' => $ctx['recipient_idx'],
            'recipient_name' => $ctx['recipient_name'],
            'service_id' => $service?->id,
            'service_pricing_id' => $option?->id,
            'measurement_id' => $measurementId,
            'garment_part' => $part,
            'option_label' => mb_substr(trim((string) ($raw['option_label'] ?? $option?->label ?? $raw['option'] ?? '')), 0, 120) ?: null,
            'sold_as' => $soldAs,
            'garments_per_unit' => $garmentsPerUnit,
            'cut' => self::cleanCut($raw['cut'] ?? $ctx['default_cut']),
            'sizing_method' => $sizingMethod,
            'standard_size' => $stdSize !== '' ? mb_substr($stdSize, 0, 50) : ($sizingMethod === JobOrderItem::SIZING_CUSTOM ? JobOrder::CUSTOM_SIZE : ($sizingMethod === JobOrderItem::SIZING_SHOP ? JobOrder::SHOP_SIZED : null)),
            'standard_size_bottom' => $stdBottom !== '' ? mb_substr($stdBottom, 0, 50) : null,
            'quantity' => $qty,
            'garment_count' => $qty * $garmentsPerUnit,
            'unit_price' => round($unitPrice, 2),
            'add_on_total' => 0.0,
            'line_total' => round($unitPrice * $qty, 2),
            'measurement_snapshot' => null,
            'sleeve_style' => isset($raw['sleeve_style']) ? mb_substr(trim((string) $raw['sleeve_style']), 0, 40) : null,
            'notes' => isset($raw['notes']) ? mb_substr(trim((string) $raw['notes']), 0, 1000) : null,
            'completed_qty' => 0,
            'sort_order' => (int) ($ctx['sort_order'] ?? 0),
            'inline_metrics' => $metrics,
            'invalid_pricing' => $invalidPricing,
        ];
    }

    /** A size as sent, trimmed; the old "To be measured" becomes "Measure at shop" (one word for one meaning). */
    private static function cleanSizeLabel(mixed $label): string
    {
        $val = trim((string) $label);

        return strcasecmp($val, 'To be measured') === 0 ? JobOrder::SHOP_SIZED : $val;
    }

    /**
     * The first size that the service's chart doesn't allow for that person's cut, as [field, message], or null. A size
     * typed in another spelling ("m" for "M") is rewritten to the chart's own spelling on the line. With no chart at
     * all, the service takes no chart sizes: measurements or "Measure at shop" instead.
     *
     * @param  array<int, array<string, mixed>>  $items  prepared lines (still carrying recipient_name)
     */
    public static function sizeProblem(?Service $service, Store $store, array &$items): ?array
    {
        if (! $service) {
            return null;
        }
        $special = [JobOrder::CUSTOM_SIZE, JobOrder::SHOP_SIZED];
        $standards = null;
        foreach ($items as $i => $item) {
            if (($item['sizing_method'] ?? null) === JobOrderItem::SIZING_SAVED) {
                continue;
            }
            $fields = ($item['garment_part'] ?? null) === JobOrderItem::PART_BOTH
                ? ['standard_size' => 'top', 'standard_size_bottom' => 'bottom']
                : ['standard_size' => null];
            foreach ($fields as $field => $piece) {
                $label = trim((string) ($item[$field] ?? ''));
                if ($label === '' || in_array($label, $special, true)) {
                    continue;
                }
                $standards ??= StandardSizeCharts::resolve($store, $service);
                $who = trim((string) ($item['recipient_name'] ?? ''));
                $whose = ($who !== '' ? "{$who}'s " : '').($piece ? "{$piece} " : '').'size';
                if (! $standards['has_shop_chart']) {
                    return ["items.{$i}.{$field}", ucfirst($whose)." \"{$label}\" can't be used: this service has no size chart yet. Give the measurements, or choose Measure at shop."];
                }
                $cut = $item['cut'] ?? null;
                $allowed = StandardSizeCharts::sizesForCut($standards['standard_size_chart'], $cut);
                $match = collect($allowed)->first(fn ($s) => strcasecmp($s, $label) === 0);
                if ($match === null) {
                    $forCut = StandardSizeCharts::canonicalCut($cut) ?? trim((string) $cut);
                    $list = $allowed === [] ? 'none' : implode(', ', $allowed);

                    return ["items.{$i}.{$field}", ucfirst($whose)." \"{$label}\" is not on the shop's chart".($forCut !== '' ? " for {$forCut}" : '')." ({$list})."];
                }
                $items[$i][$field] = $match;
                $chartRows[$i][$piece ?? ($item['garment_part'] ?? 'garment')] = self::chartRowFor($standards['standard_size_chart'], $cut, $match);
            }
        }

        // What each chart size measured when the order was placed (2026-12-02), so a later chart edit never changes an
        // order already made. Only on lines sized from the chart; a measured line keeps its own measurements.
        foreach ($chartRows ?? [] as $i => $pieces) {
            if (($items[$i]['sizing_method'] ?? null) === JobOrderItem::SIZING_STANDARD && empty($items[$i]['measurement_snapshot'])) {
                $items[$i]['measurement_snapshot'] = [
                    'chart_sizes' => ['unit' => $standards['standard_size_chart']['unit'] ?? 'in', 'pieces' => $pieces],
                    'captured_at' => now()->toIso8601String(),
                ];
            }
        }

        return null;
    }

    /** The chart row of one size for one cut (its own cut's row, else the Unisex one), as size, cut and values. */
    private static function chartRowFor(array $chart, ?string $cut, string $size): array
    {
        $key = StandardSizeCharts::cutKey((string) $cut);
        $rows = array_values(array_filter((array) ($chart['rows'] ?? []), fn ($r) => is_array($r) && strcasecmp(trim((string) ($r['size'] ?? '')), $size) === 0));
        $row = collect($rows)->first(fn ($r) => StandardSizeCharts::cutKey((string) ($r['cut'] ?? 'Unisex')) === $key)
            ?? collect($rows)->first(fn ($r) => StandardSizeCharts::cutKey((string) ($r['cut'] ?? 'Unisex')) === 'unisex')
            ?? ($rows[0] ?? []);

        return ['size' => $size, 'cut' => (string) ($row['cut'] ?? ''), 'values' => (array) ($row['values'] ?? [])];
    }

    private static function hasNonUnitMetric(array $metrics): bool
    {
        foreach ($metrics as $k => $v) {
            if ($k !== 'unit' && $k !== 'garment' && $v !== null && trim((string) $v) !== '') {
                return true;
            }
        }

        return false;
    }

    private static function cleanCut(mixed $cut): ?string
    {
        $val = trim((string) $cut);

        return $val !== '' ? mb_substr($val, 0, 40) : null;
    }

    private static function extractExtraFields(array $row): array
    {
        $reserved = [
            'name', 'player_name', 'wearer_name', 'recipient_name', 'gender', 'cut', 'completed',
            'items', 'pricing_id', 'service_pricing_id', 'garment_part', 'measure_area',
            'option', 'option_label', 'sold_as', 'quantity', 'qty', 'sizing_method',
            'size', 'top_size', 'standard_size', 'bottom_size', 'standard_size_bottom',
            'measurement_id', 'metrics', 'fit_metrics', 'fit', 'unit', 'sleeve_style', 'notes',
        ];

        $extra = is_array($row['extra'] ?? null) ? $row['extra'] : [];
        foreach ($row as $k => $v) {
            if (! in_array($k, $reserved, true) && $v !== null && $v !== '' && ! is_array($v)) {
                $extra[$k] = is_string($v) ? mb_substr(trim($v), 0, 255) : $v;
            }
        }

        return $extra;
    }

    private static function fail(string $field, string $message): array
    {
        return [
            'recipients' => [],
            'items' => [],
            'legacy_roster' => [],
            'is_bulk' => false,
            'errors' => [$field => [$message]],
            'error_message' => $message,
        ];
    }
}
