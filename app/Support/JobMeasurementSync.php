<?php

namespace App\Support;

use App\Models\JobOrder;
use App\Models\Measurement;
use App\Models\Store;

class JobMeasurementSync
{
    /**
     * The part of the body an online order measured (Joshua's customer order: top / bottom / both), in the team
     * lead's `garment` words that his measurement form reads (top, bottom, full_set).
     */
    private static function garmentForArea(mixed $area): ?string
    {
        return match ($area) {
            'top' => 'top',
            'bottom' => 'bottom',
            'both' => 'full_set',
            default => null,
        };
    }

    /**
     * Synchronize body measurements and sheets from a job order's custom_order_data
     * into the customer's measurement profiles in the database and link measurement_id.
     *
     * $source records who provided the measurements: customer self-service input
     * passes 'customer'; shop-entered data (job creation/updates, backfill) keeps
     * the 'store_owner' default.
     */
    public static function syncForJob(Store $store, JobOrder $jobOrder, string $source = 'store_owner'): ?Measurement
    {
        $profile = self::syncGarmentProfile($store, $jobOrder, $source);
        // The body numbers also go to the person's one "Body measurements" profile, so the next garment can start from them.
        if ($profile && $jobOrder->customer_id) {
            $data = $jobOrder->custom_order_data ?? [];
            $individual = is_array($data['individual_measurements'] ?? null) ? $data['individual_measurements'] : [];
            self::updateBodyProfile(
                $store, (int) $jobOrder->customer_id, trim((string) ($data['wearer_name'] ?? '')), $individual,
                ($individual['unit'] ?? null) === 'cm' ? 'cm' : 'in', $source, 'Updated from Job Order '.$jobOrder->order_number,
            );
        }

        return $profile;
    }

    /** The garment's own profile ("{Garment} Profile"): the next version when the numbers changed. */
    private static function syncGarmentProfile(Store $store, JobOrder $jobOrder, string $source): ?Measurement
    {
        $customData = $jobOrder->custom_order_data ?? [];
        $individual = $customData['individual_measurements'] ?? [];

        $metrics = [];
        if (is_array($individual)) {
            foreach ($individual as $k => $v) {
                if ($k !== 'unit' && $v !== null && trim((string) $v) !== '') {
                    $metrics[$k] = trim((string) $v);
                }
            }
        }

        $sheets = [];
        if (! empty($customData['measurement_sheets']) && is_array($customData['measurement_sheets'])) {
            $sheets = array_values(array_filter($customData['measurement_sheets'], fn ($u) => ! empty($u)));
        }

        // If no typed metrics and no sheet photos, there is nothing to store as a profile
        if (empty($metrics) && empty($sheets)) {
            return null;
        }

        // A profile also keeps its unit and what it was made for. Those aren't
        // measurements, so they never count as a change; a new version keeps them.
        // `==` (not `===`): the same values in another order are not a change either.
        // Keys starting with "_" (`_area` / `_unit` on profiles saved before `unit` / `garment`) are ignored too.
        $unit = ($individual['unit'] ?? null) === 'cm' ? 'cm' : 'in';
        $sameAs = fn (Measurement $m) => array_filter(
            array_diff_key($m->metrics ?? [], ['unit' => 1, 'garment' => 1]),
            fn ($k) => ! str_starts_with((string) $k, '_'),
            ARRAY_FILTER_USE_KEY,
        ) == $metrics && ($m->photo_urls ?? []) == $sheets;
        $orderGarment = self::garmentForArea($customData['measure_area'] ?? null);
        $withExtras = fn (?Measurement $m) => $metrics + ['unit' => $unit]
            + (! empty($m?->metrics['garment']) ? ['garment' => $m->metrics['garment']] : ($orderGarment ? ['garment' => $orderGarment] : []));

        $customerId = $jobOrder->customer_id;
        if (! $customerId) {
            return null;
        }

        $garment = ! empty($jobOrder->garment_category)
            ? ucfirst(str_replace('_', ' ', $jobOrder->garment_category))
            : (! empty($jobOrder->service?->name) ? ucfirst($jobOrder->service->name) : 'Standard');
        // The customer who orders is not always the one who wears it: a named wearer gets a profile of their own,
        // so measuring a child never replaces the parent's profile for the same garment.
        $wearer = trim((string) ($customData['wearer_name'] ?? ''));
        $profileName = $wearer !== '' ? "{$wearer} — {$garment} Profile" : "{$garment} Profile";

        // 1. Check if job already has a valid linked measurement
        if ($jobOrder->measurement_id) {
            $existing = Measurement::where('store_id', $store->id)
                ->where('customer_id', $customerId)
                ->where('id', $jobOrder->measurement_id)
                ->first();

            if ($existing) {
                // If metrics and sheets are identical, keep it as is
                if ($sameAs($existing)) {
                    return $existing;
                }

                // If superseded_at is null, supersede and create the next version
                if ($existing->superseded_at === null) {
                    $existing->update(['superseded_at' => now()]);
                    $next = $store->measurements()->create([
                        'customer_id' => $customerId,
                        'source' => $source,
                        'profile_name' => $existing->profile_name,
                        'version' => $existing->version + 1,
                        'metrics' => $withExtras($existing),
                        'photo_urls' => $sheets,
                        'notes' => 'Updated from Job Order ' . $jobOrder->order_number,
                        'status' => 'finalized',
                    ]);
                    $jobOrder->update(['measurement_id' => $next->id]);
                    return $next;
                }
            }
        }

        // 2. Look for an existing active profile for this customer and profile name
        $activeProfile = Measurement::where('store_id', $store->id)
            ->where('customer_id', $customerId)
            ->where('profile_name', $profileName)
            ->whereNull('superseded_at')
            ->first();

        if ($activeProfile) {
            if ($sameAs($activeProfile)) {
                if ($jobOrder->measurement_id !== $activeProfile->id) {
                    $jobOrder->update(['measurement_id' => $activeProfile->id]);
                }
                return $activeProfile;
            }

            // Metrics or photos changed — supersede current version and create next version
            $activeProfile->update(['superseded_at' => now()]);
            $next = $store->measurements()->create([
                'customer_id' => $customerId,
                'source' => $source,
                'profile_name' => $profileName,
                'version' => $activeProfile->version + 1,
                'metrics' => $withExtras($activeProfile),
                'photo_urls' => $sheets,
                'notes' => 'Recorded from Job Order ' . $jobOrder->order_number,
                'status' => 'finalized',
            ]);
            $jobOrder->update(['measurement_id' => $next->id]);
            return $next;
        }

        // 3. Create brand-new profile (Version 1)
        $newProfile = $store->measurements()->create([
            'customer_id' => $customerId,
            'source' => $source,
            'profile_name' => $profileName,
            'version' => 1,
            'metrics' => $withExtras(null),
            'photo_urls' => $sheets,
            'notes' => 'Auto-recorded from Job Order ' . $jobOrder->order_number,
            'status' => 'finalized',
        ]);

        $jobOrder->update(['measurement_id' => $newProfile->id]);
        return $newProfile;
    }

    /** What the garment is called in a profile name: its category, else the service, else "Standard". */
    private static function garmentName(JobOrder $jobOrder): string
    {
        return ! empty($jobOrder->garment_category)
            ? ucfirst(str_replace('_', ' ', $jobOrder->garment_category))
            : (! empty($jobOrder->service?->name) ? ucfirst($jobOrder->service->name) : 'Standard');
    }

    /**
     * Saves measurements under one profile name for a customer: the next version of the current profile with that exact
     * name (history kept), a new profile when the name is new. Other profiles are never touched.
     *
     * @param  array<string,string>  $metrics
     * @param  list<string>  $photos
     */
    public static function saveProfile(Store $store, int $customerId, string $profileName, array $metrics, array $photos, string $source, string $note): Measurement
    {
        $active = Measurement::where('store_id', $store->id)
            ->where('customer_id', $customerId)
            ->where('profile_name', $profileName)
            ->whereNull('superseded_at')
            ->first();

        if ($active && $active->metrics === $metrics && $active->photo_urls === $photos) {
            return $active;
        }
        if ($active) {
            $active->update(['superseded_at' => now()]);
        }

        return $store->measurements()->create([
            'customer_id' => $customerId,
            'source' => $source,
            'profile_name' => $profileName,
            'version' => $active ? $active->version + 1 : 1,
            'metrics' => $metrics,
            'photo_urls' => $photos,
            'notes' => $note,
            'status' => 'finalized',
        ]);
    }

    /**
     * A team order's Custom Fit wearers: each one's typed measuring points (`fit_metrics` on their row) become that
     * person's own profile, "{Name} — {Garment} Profile", and the row keeps the profile's id. Wearers never share a
     * profile, and a wearer measured again later gets the next version of their own. Rows with no typed points are
     * left as they are (a chart size, or a profile already linked).
     */
    public static function syncRoster(Store $store, JobOrder $jobOrder, string $source = 'store_owner'): void
    {
        $data = (array) $jobOrder->custom_order_data;
        $roster = $data['team_roster'] ?? null;
        if (! is_array($roster) || $roster === [] || ! $jobOrder->customer_id) {
            return;
        }

        $garment = self::garmentName($jobOrder);
        $unit = ($data['roster_unit'] ?? 'in') === 'cm' ? 'cm' : 'in';
        foreach ($roster as $i => $row) {
            if (! is_array($row)) {
                continue;
            }
            $points = [];
            foreach ((array) ($row['fit_metrics'] ?? []) as $label => $value) {
                if (trim((string) $value) !== '') {
                    $points[(string) $label] = trim((string) $value);
                }
            }
            unset($row['fit_metrics']);
            if ($points !== [] && empty($row['measurement_id'])) {
                $who = trim((string) ($row['name'] ?? $row['player_name'] ?? '')) ?: 'Person '.($i + 1);
                $profile = self::saveProfile(
                    $store, (int) $jobOrder->customer_id, "{$who} — {$garment} Profile",
                    $points + ['unit' => $unit, 'garment' => self::garmentForArea($row['measure_area'] ?? null) ?? 'full_set'], [], $source, 'Recorded from Job Order '.$jobOrder->order_number,
                );
                $row['measurement_id'] = $profile->id;
            }
            $roster[$i] = $row;
        }

        $jobOrder->update(['custom_order_data' => array_merge($data, ['team_roster' => $roster])]);
    }

    /**
     * Body measurements are the same for every garment: around the body and across it. Lengths (top, sleeve, inseam,
     * pants) depend on the garment and its style, so they stay in that garment's profile.
     */
    public const BODY_KEYS = [
        'chest', 'bust', 'underbust', 'shoulders', 'shoulder', 'neck', 'back_width', 'front_width', 'armhole',
        'bust_point_width', 'bust_point_height', 'bicep', 'elbow', 'forearm', 'wrist',
        'waist', 'abdomen', 'high_hip', 'hips', 'thigh', 'knee', 'calf', 'front_rise', 'back_rise', 'crotch_depth',
    ];

    public const BODY_PROFILE = 'Body measurements';

    /** "Body measurements", or "Ana — Body measurements" for someone the customer orders for. */
    public static function bodyProfileName(string $wearer): string
    {
        return $wearer !== '' ? "{$wearer} — ".self::BODY_PROFILE : self::BODY_PROFILE;
    }

    private static function convert(string $value, string $from, string $to): string
    {
        if ($from === $to) {
            return $value;
        }
        $n = $to === 'cm' ? (float) $value * 2.54 : (float) $value / 2.54;

        return rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.');
    }

    /** The body numbers of a profile's metrics, in `$unit`. */
    private static function bodyValues(array $metrics, string $unit): array
    {
        $from = (($metrics['unit'] ?? $metrics['_unit'] ?? 'in') === 'cm') ? 'cm' : 'in';
        $out = [];
        foreach (self::BODY_KEYS as $k) {
            $v = trim((string) ($metrics[$k] ?? ''));
            if ($v !== '' && is_numeric($v)) {
                $out[$k] = self::convert($v, $from, $unit);
            }
        }

        return $out;
    }

    /**
     * Keeps the person's one "Body measurements" profile up to date: the body numbers just measured replace the old
     * ones, the others stay (converted when the unit changed). A new version only when a number changed.
     *
     * @param  array<string,mixed>  $metrics  the measurements just taken, in `$unit`
     */
    public static function updateBodyProfile(Store $store, int $customerId, string $wearer, array $metrics, string $unit, string $source, string $note): ?Measurement
    {
        $unit = $unit === 'cm' ? 'cm' : 'in';
        $new = self::bodyValues($metrics + ['unit' => $unit], $unit);
        if ($new === []) {
            return null;
        }
        $name = self::bodyProfileName($wearer);
        $active = Measurement::where('store_id', $store->id)
            ->where('customer_id', $customerId)
            ->where('profile_name', $name)
            ->whereNull('superseded_at')
            ->first();

        $merged = array_merge($active ? self::bodyValues((array) $active->metrics, $unit) : [], $new);
        $ordered = [];
        foreach (self::BODY_KEYS as $k) {
            if (isset($merged[$k])) {
                $ordered[$k] = $merged[$k];
            }
        }
        $final = $ordered + ['unit' => $unit, 'garment' => 'body'];
        if ($active && $active->metrics == $final) {
            return $active;
        }

        return self::saveProfile($store, $customerId, $name, $final, [], $source, $note);
    }

    /**
     * Customers measured before there was a "Body measurements" profile: one is made from their garment profiles
     * (the newest number wins), once per person. Nothing happens for someone who already has one.
     */
    public static function ensureBodyProfiles(Store $store, int $customerId): void
    {
        $active = Measurement::where('store_id', $store->id)
            ->where('customer_id', $customerId)
            ->whereNull('superseded_at')
            ->orderBy('updated_at')
            ->orderBy('id')
            ->get();
        $byWearer = [];
        foreach ($active as $m) {
            if (($m->metrics['garment'] ?? null) === 'body' || str_ends_with((string) $m->profile_name, self::BODY_PROFILE)) {
                $byWearer[$m->profile_name === self::BODY_PROFILE ? '' : trim(explode(' — ', (string) $m->profile_name, 2)[0])] = false;
                continue;
            }
            $wearer = str_contains((string) $m->profile_name, ' — ') ? trim(explode(' — ', (string) $m->profile_name, 2)[0]) : '';
            if (($byWearer[$wearer] ?? null) === false) {
                continue;
            }
            $byWearer[$wearer][] = $m;
        }
        foreach ($byWearer as $wearer => $profiles) {
            if ($profiles === false || $profiles === []) {
                continue;
            }
            $newest = end($profiles);
            $unit = (($newest->metrics['unit'] ?? $newest->metrics['_unit'] ?? 'in') === 'cm') ? 'cm' : 'in';
            $merged = [];
            foreach ($profiles as $m) {
                $merged = array_merge($merged, self::bodyValues((array) $m->metrics, $unit));
            }
            if ($merged !== []) {
                self::updateBodyProfile($store, $customerId, (string) $wearer, $merged, $unit, $newest->source ?: 'store_owner', 'Gathered from your saved profiles');
            }
        }
    }

    /**
     * Auto-sync any unlinked job orders for a customer into their measurement profiles.
     */
    public static function syncForCustomer(Store $store, int $customerId): void
    {
        $jobs = JobOrder::where('store_id', $store->id)
            ->where('customer_id', $customerId)
            ->get();

        foreach ($jobs as $job) {
            if (! $job->measurement_id || ! Measurement::where('id', $job->measurement_id)->exists()) {
                self::syncForJob($store, $job);
            }
        }
        self::ensureBodyProfiles($store, $customerId);
    }
}
