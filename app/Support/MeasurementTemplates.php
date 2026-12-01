<?php

namespace App\Support;

use App\Models\Service;

/**
 * The body measurements a service asks for (2026-11-29). The shop sets them on the service; the customer only picks the
 * service and gets that form — never a Top / Bottom / Set choice. Mirrors sutura-client/src/lib/measurementTemplates.ts.
 *
 * A config is stored on services.measurement_config:
 *   profile:       none | top | bottom | top_bottom | one_piece
 *   fields:        { key: required | optional } — keys not listed are off
 *   sizing:        custom (the customer's body measurements) and/or standard (a size from the service's chart)
 *   sleeve_styles: the sleeve lengths offered (asked only when there are two or more)
 *
 * Every field is a BODY measurement (taken on the person), never a finished-garment dimension. The keys are the ones the
 * job order, the measurement profiles and the shop's measurement form already use (chest, top_length, pants_length…).
 * Accessory templates (socks, gloves, headwear) are not part of SUTURA's approved scope and are not offered.
 */
final class MeasurementTemplates
{
    public const PROFILES = ['none', 'top', 'bottom', 'top_bottom', 'one_piece'];

    public const RULES = ['required', 'optional'];

    public const SIZING = ['custom', 'standard'];

    public const SLEEVE_STYLES = ['sleeveless', 'short', 'elbow', 'three_quarter', 'full', 'custom'];

    private const UPPER = ['chest', 'shoulders', 'neck', 'top_length', 'waist', 'hips', 'back_width', 'front_width', 'armhole', 'bust_point_width', 'bust_point_height', 'underbust'];

    private const SLEEVES = ['sleeve', 'bicep', 'elbow', 'forearm', 'wrist', 'cuff'];

    private const WAIST_HIP = ['waist', 'abdomen', 'high_hip', 'hips'];

    private const LEGS = ['thigh', 'knee', 'calf', 'leg_opening', 'front_rise', 'back_rise', 'crotch_depth', 'inseam', 'pants_length'];

    /** The keys each profile can ask for. */
    public static function keysFor(string $profile): array
    {
        return array_values(array_unique(match ($profile) {
            'top' => [...self::UPPER, ...self::SLEEVES],
            'bottom' => [...self::WAIST_HIP, ...self::LEGS],
            'top_bottom' => [...self::UPPER, ...self::SLEEVES, ...self::WAIST_HIP, ...self::LEGS],
            'one_piece' => [...self::UPPER, ...self::SLEEVES],
            default => [],
        }));
    }

    /** The usual fields when a shop picks a profile (it can switch any of them on, off or optional). */
    public static function defaultFields(string $profile): array
    {
        $top = ['chest' => 'required', 'shoulders' => 'required', 'top_length' => 'required', 'sleeve' => 'required', 'neck' => 'optional', 'waist' => 'optional'];
        $bottom = ['waist' => 'required', 'hips' => 'required', 'inseam' => 'required', 'pants_length' => 'required', 'thigh' => 'optional', 'leg_opening' => 'optional'];

        return match ($profile) {
            'top' => $top,
            'bottom' => $bottom,
            'top_bottom' => array_merge($top, $bottom),
            'one_piece' => ['chest' => 'required', 'waist' => 'required', 'hips' => 'required', 'shoulders' => 'required', 'top_length' => 'required', 'sleeve' => 'optional', 'armhole' => 'optional'],
            default => [],
        };
    }

    /** The part of the outfit an order of this profile covers (the job order's measure_area). */
    public static function areaFor(string $profile): ?string
    {
        return match ($profile) {
            'top' => 'top',
            'bottom' => 'bottom',
            'top_bottom', 'one_piece' => 'both',
            default => null,
        };
    }

    /** Validation rules for a service's measurement_config. */
    public static function rules(): array
    {
        return [
            'measurement_config' => ['nullable', 'array'],
            'measurement_config.profile' => ['required_with:measurement_config', 'string', 'in:'.implode(',', self::PROFILES)],
            'measurement_config.fields' => ['nullable', 'array'],
            'measurement_config.fields.*' => ['string', 'in:'.implode(',', self::RULES)],
            'measurement_config.sizing' => ['nullable', 'array'],
            'measurement_config.sizing.*' => ['string', 'in:'.implode(',', self::SIZING)],
            'measurement_config.sleeve_styles' => ['nullable', 'array'],
            'measurement_config.sleeve_styles.*' => ['string', 'in:'.implode(',', self::SLEEVE_STYLES)],
        ];
    }

    /** What is wrong with a config that the rules above can't see (a field the profile doesn't have, nothing to fill in). */
    public static function problem(?array $config): ?string
    {
        if (! $config || ($config['profile'] ?? 'none') === 'none') {
            return null;
        }
        $allowed = self::keysFor($config['profile']);
        foreach (array_keys((array) ($config['fields'] ?? [])) as $key) {
            if (! in_array($key, $allowed, true)) {
                return "\"{$key}\" is not a measurement of this kind of garment.";
            }
        }
        if (in_array('custom', (array) ($config['sizing'] ?? ['custom']), true) && empty($config['fields'])) {
            return 'Turn on at least one measurement, or offer standard sizes only.';
        }
        if (empty($config['sizing'])) {
            return 'Choose how customers give their size: their measurements, a standard size, or both.';
        }

        return null;
    }

    /** A clean copy to store: known keys only, in library order. */
    public static function normalize(?array $config): ?array
    {
        if (! $config) {
            return null;
        }
        $profile = in_array($config['profile'] ?? null, self::PROFILES, true) ? $config['profile'] : 'none';
        $fields = [];
        foreach (self::keysFor($profile) as $key) {
            $rule = $config['fields'][$key] ?? null;
            if (in_array($rule, self::RULES, true)) {
                $fields[$key] = $rule;
            }
        }

        return [
            'profile' => $profile,
            'fields' => $profile === 'none' ? [] : $fields,
            'sizing' => array_values(array_intersect(self::SIZING, (array) ($config['sizing'] ?? ['custom']))),
            'sleeve_styles' => array_values(array_intersect(self::SLEEVE_STYLES, (array) ($config['sleeve_styles'] ?? []))),
        ];
    }

    /**
     * The config an order of this service runs under: the shop's own, else one worked out from what the service already
     * says (a service saved before 2026-11-29): no body measurements asked → none; otherwise the parts its price options
     * cover (top / bottom / both), else top and bottom, with the usual fields, all optional. Never taken from the name.
     */
    public static function forService(Service $service): array
    {
        $saved = self::normalize(is_array($service->measurement_config) ? $service->measurement_config : null);
        if ($saved) {
            return $saved;
        }

        $hasChart = ! empty($service->size_chart_rows) || ! empty($service->size_chart_image_url);
        if (($service->measurement_requirement ?? null) === 'none') {
            return ['profile' => 'none', 'fields' => [], 'sizing' => $hasChart ? ['standard'] : [], 'sleeve_styles' => []];
        }
        $covers = $service->relationLoaded('pricing') ? $service->pricing->pluck('covers')->filter()->unique()->values()->all() : [];
        $profile = $covers === ['top'] ? 'top' : ($covers === ['bottom'] ? 'bottom' : 'top_bottom');

        // The shop never said which are required, so none is: nothing new is demanded of customers until it does.
        $fields = array_map(fn () => 'optional', self::defaultFields($profile));

        return ['profile' => $profile, 'fields' => $fields, 'sizing' => $hasChart ? ['custom', 'standard'] : ['custom'], 'sleeve_styles' => []];
    }

    /**
     * One config for a combo set: the parts of all its services together (a shirt and a pants service = top & bottom),
     * every field any of them asks for (required wins), and the sizing ways all of them allow.
     *
     * @param  array<int, array>  $configs
     */
    public static function combine(array $configs): array
    {
        $configs = array_values(array_filter($configs, fn ($c) => ($c['profile'] ?? 'none') !== 'none'));
        if ($configs === []) {
            return ['profile' => 'none', 'fields' => [], 'sizing' => [], 'sleeve_styles' => []];
        }
        if (count($configs) === 1) {
            return $configs[0];
        }
        $profiles = array_unique(array_column($configs, 'profile'));
        $profile = $profiles === ['one_piece'] ? 'one_piece' : 'top_bottom';
        $fields = [];
        foreach ($configs as $c) {
            foreach ((array) $c['fields'] as $key => $rule) {
                $fields[$key] = ($fields[$key] ?? null) === 'required' ? 'required' : $rule;
            }
        }
        $sizing = array_values(array_intersect(self::SIZING, ...array_map(fn ($c) => (array) $c['sizing'], $configs)));

        return self::normalize([
            'profile' => $profile,
            'fields' => $fields,
            'sizing' => $sizing ?: ['custom'],
            'sleeve_styles' => array_values(array_unique(array_merge(...array_map(fn ($c) => (array) ($c['sleeve_styles'] ?? []), $configs)))),
        ]);
    }

    /** "three_quarter" → "Three-quarter length". */
    public static function sleeveLabel(string $style): string
    {
        return match ($style) {
            'sleeveless' => 'Sleeveless',
            'short' => 'Short sleeve',
            'elbow' => 'Elbow length',
            'three_quarter' => 'Three-quarter length',
            'full' => 'Full length',
            default => 'Custom length',
        };
    }

    /** The highest value a measurement can have in a unit (the order form's own limits). */
    public static function maxFor(string $unit): int
    {
        return $unit === 'cm' ? 200 : 80;
    }

    /**
     * Older measurement keys an order may still carry. "length" is the team lead's old name for the top's length (his
     * online order accepted it next to top_length / pants_length). It is kept as it was sent, never renamed or merged.
     */
    public const LEGACY_ORDER_KEYS = ['length'];

    /**
     * Every measurement an online order may carry for a part (2026-12-01): all the fields of that part's sections, so the
     * required ones, the optional ones and the ones the customer adds with "Add a measurement" are all kept, plus the old
     * "length". The team lead's keys (chest, waist, hips, shoulders, top_length, pants_length, neck, sleeve, inseam) are
     * all in it. Any other key is not a measurement and is left out.
     */
    public static function orderKeys(?string $profile): array
    {
        $profile = in_array($profile, ['top', 'bottom', 'top_bottom', 'one_piece'], true) ? $profile : 'top_bottom';

        return array_values(array_unique([...self::keysFor($profile), ...self::LEGACY_ORDER_KEYS]));
    }

    /** The profile whose keys a garment part may carry (top, bottom, both or one piece; anything else = top & bottom). */
    public static function profileForPart(?string $part): string
    {
        return match ($part) {
            'top' => 'top',
            'bottom' => 'bottom',
            'one_piece' => 'one_piece',
            default => 'top_bottom',
        };
    }

    /**
     * One person's typed measurements, checked the same way for a single order and for each garment of a mixed order:
     * the unit (in or cm), then every allowed key with a number above 0 and at most maxFor(unit). Empty values are skipped.
     * Returns the clean metrics (null when no number was typed) and, when a value is not a valid number, its key.
     *
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $allowed
     * @return array{metrics: ?array<string, string>, bad_key: ?string, unit: string, max: int}
     */
    public static function cleanOrderMetrics(array $raw, array $allowed): array
    {
        $unit = ($raw['unit'] ?? 'in') === 'cm' ? 'cm' : 'in';
        $max = self::maxFor($unit);
        $metrics = ['unit' => $unit];
        foreach ($allowed as $key) {
            $value = $raw[$key] ?? null;
            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }
            if (! is_numeric($value) || $value <= 0 || $value > $max) {
                return ['metrics' => null, 'bad_key' => $key, 'unit' => $unit, 'max' => $max];
            }
            $metrics[$key] = (string) (0 + $value);
        }

        return ['metrics' => count($metrics) > 1 ? $metrics : null, 'bad_key' => null, 'unit' => $unit, 'max' => $max];
    }
}
