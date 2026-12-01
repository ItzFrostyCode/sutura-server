<?php

namespace App\Support;

/**
 * Validation rules for the body measurements a walk-in bulk order keeps on each
 * team_roster row (one row per person). Laravel's validated() drops any array key
 * without a rule, so these must be listed or the measurements are silently lost.
 * Same limits as an online order's member measurements: numbers above 0, up to 200.
 */
class RosterMeasurementRules
{
    public const MEASUREMENT_KEYS = ['chest', 'waist', 'hips', 'shoulders', 'top_length', 'pants_length', 'neck', 'sleeve', 'inseam'];

    /** @return array<string, array<int, string>> */
    public static function rules(string $prefix = 'custom_order_data.team_roster.*'): array
    {
        $rules = [
            "$prefix.unit" => ['nullable', 'in:in,cm'],
            "$prefix.measure_at_shop" => ['nullable', 'boolean'],
        ];
        foreach (self::MEASUREMENT_KEYS as $key) {
            $rules["$prefix.$key"] = ['nullable', 'numeric', 'gt:0', 'max:200'];
        }
        $rules["$prefix.qty"] = ['nullable', 'integer', 'min:1', 'max:2500'];
        $rules["$prefix.quantity"] = ['nullable', 'integer', 'min:1', 'max:2500'];
        $rules["$prefix.measure_area"] = ['nullable', 'string', 'in:top,bottom,both,one_piece,other'];
        $rules["$prefix.garment_part"] = ['nullable', 'string', 'in:top,bottom,both,one_piece,other'];
        $rules["$prefix.pricing_id"] = ['nullable', 'integer', 'min:1'];
        $rules["$prefix.measurement_id"] = ['nullable', 'integer', 'min:1'];
        $rules["$prefix.sizing_method"] = ['nullable', 'string', 'in:standard,custom,saved,shop'];
        $rules["$prefix.cut"] = ['nullable', 'string', 'max:40'];
        $rules["$prefix.option"] = ['nullable', 'string', 'max:120'];
        $rules["$prefix.sold_as"] = ['nullable', 'string', 'in:garment,set'];
        $rules["$prefix.sleeve_style"] = ['nullable', 'string', 'max:40'];
        $rules["$prefix.fit"] = ['nullable', 'string', 'max:500'];
        $rules["$prefix.fit_metrics"] = ['nullable', 'array'];
        $rules["$prefix.fit_metrics.*"] = ['nullable'];

        return $rules;
    }

    /** Shared validation rules for multi-garment `items[]`, bulk `recipients[]`, and `roster_import_id`. */
    public static function normalizedPayloadRules(?int $storeId = null): array
    {
        $rules = [
            'items' => ['nullable', 'array', 'max:250'],
            'items.*' => ['array'],
            'items.*.pricing_id' => ['nullable', 'integer', 'min:1'],
            'items.*.service_pricing_id' => ['nullable', 'integer', 'min:1'],
            'items.*.garment_part' => ['nullable', 'string', 'in:top,bottom,both,one_piece,other'],
            'items.*.measure_area' => ['nullable', 'string', 'in:top,bottom,both,one_piece,other'],
            'items.*.option_label' => ['nullable', 'string', 'max:120'],
            'items.*.sold_as' => ['nullable', 'string', 'in:garment,set'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:2500'],
            'items.*.cut' => ['nullable', 'string', 'max:40'],
            'items.*.sizing_method' => ['nullable', 'string', 'in:standard,custom,saved,shop'],
            'items.*.standard_size' => ['nullable', 'string', 'max:50'],
            'items.*.standard_size_bottom' => ['nullable', 'string', 'max:50'],
            'items.*.size' => ['nullable', 'string', 'max:50'],
            'items.*.bottom_size' => ['nullable', 'string', 'max:50'],
            'items.*.measurement_id' => ['nullable', 'integer', 'min:1'],
            'items.*.metrics' => ['nullable', 'array'],
            'items.*.metrics.*' => ['nullable'],
            'items.*.wearer_name' => ['nullable', 'string', 'max:255'],
            'items.*.sleeve_style' => ['nullable', 'string', 'max:40'],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
            'recipients' => ['nullable', 'array', 'max:2500'],
            'recipients.*' => ['array'],
            'recipients.*.name' => ['nullable', 'string', 'max:255'],
            'recipients.*.gender' => ['nullable', 'string', 'in:male,female,unisex'],
            'recipients.*.cut' => ['nullable', 'string', 'max:40'],
            'recipients.*.extra' => ['nullable', 'array'],
            'recipients.*.completed' => ['nullable', 'boolean'],
            'recipients.*.items' => ['nullable', 'array', 'max:25'],
            'recipients.*.items.*' => ['array'],
            'recipients.*.items.*.pricing_id' => ['nullable', 'integer', 'min:1'],
            'recipients.*.items.*.garment_part' => ['nullable', 'string', 'in:top,bottom,both,one_piece,other'],
            'recipients.*.items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:2500'],
            'recipients.*.items.*.cut' => ['nullable', 'string', 'max:40'],
            'recipients.*.items.*.sizing_method' => ['nullable', 'string', 'in:standard,custom,saved,shop'],
            'recipients.*.items.*.standard_size' => ['nullable', 'string', 'max:50'],
            'recipients.*.items.*.standard_size_bottom' => ['nullable', 'string', 'max:50'],
            'recipients.*.items.*.size' => ['nullable', 'string', 'max:50'],
            'recipients.*.items.*.bottom_size' => ['nullable', 'string', 'max:50'],
            'recipients.*.items.*.measurement_id' => ['nullable', 'integer', 'min:1'],
            'recipients.*.items.*.metrics' => ['nullable', 'array'],
            'recipients.*.items.*.metrics.*' => ['nullable'],
            'recipients.*.items.*.notes' => ['nullable', 'string', 'max:1000'],
        ];

        $rules['roster_import_id'] = $storeId
            ? ['nullable', 'integer', \Illuminate\Validation\Rule::exists('order_roster_imports', 'id')->where('store_id', $storeId)]
            : ['nullable', 'integer'];

        return $rules;
    }
}
