<?php

namespace App\Http\Requests\Store;

use App\Models\Service;
use App\Models\ServicePricing;
use App\Support\CanonicalTaxonomy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

class StoreServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Branch managers create/edit services too (team lead's rule): the dashboard shows Services to them and
        // lets them edit (useCanManageOfferings). The route group (role:store_owner,branch_manager) is the first
        // gate; this coarse check is the second, so both must agree.
        return $this->user()->hasRole('store_owner') || $this->user()->hasRole('branch_manager');
    }

    /** A set is one top and one bottom: it cannot be sold as a set while covering only one part. */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if (is_array($this->input('measurement_config')) && ($problem = \App\Support\MeasurementTemplates::problem($this->input('measurement_config')))) {
                $v->errors()->add('measurement_config', $problem);
            }
            foreach ((array) $this->input('pricing_tiers', []) as $i => $tier) {
                if (($tier['sold_as'] ?? null) === 'set' && ($tier['covers'] ?? null) !== 'both') {
                    $v->errors()->add("pricing_tiers.$i.sold_as", 'A set is one top and one bottom: set what it covers to Top & Bottom.');
                }
            }
        });
    }

    public function rules(): array
    {
        $serviceParam = $this->route('service');
        $serviceModel = $serviceParam instanceof Service ? $serviceParam : (is_numeric($serviceParam) ? Service::find($serviceParam) : null);
        $group = (string) ($this->input('service_category') ?? $serviceModel?->service_category ?? '');
        $allowedCaps = $group !== ''
            ? CanonicalTaxonomy::capabilitiesOf($group)
            : collect(CanonicalTaxonomy::SERVICE_GROUPS)->flatMap(fn ($g) => array_keys($g['capabilities'] ?? []))->unique()->values()->all();

        return [
            ...\App\Support\OrderRequirements::offeringRules(),
            'name' => ['required', 'string', 'max:191'],
            'description' => ['nullable', 'string'],
            'categories' => ['nullable', 'array'],
            'categories.*' => ['string', 'max:100'],
            'service_types' => ['nullable', 'array'],
            'service_types.*' => [Rule::in(Service::SERVICE_TYPES)],
            // One of the 4 approved services (CanonicalTaxonomy::SERVICE_GROUPS, 2026-10-14). The order
            // types below are worked out from it on save (Service::deriveOrderTypes), not ticked.
            'service_category' => ['nullable', 'string', Rule::in([...CanonicalTaxonomy::serviceGroups(), 'printing_sublimation', 'others', 'custom_costume_creation'])],
            // Specification (Bongo's service form): the shop-page category chip — a standard one or the shop's own
            // service name — and its service type (a uniform type, etc.; free text under "Others").
            'showcase_category' => ['nullable', 'string', 'max:60'],
            'service_leaf_type' => ['nullable', 'string', 'max:100'],
            // Garments it works on (old slugs accepted, saved as the garment they were merged into) and the
            // tasks it offers — which must belong to the chosen service.
            'garment_types' => ['nullable', 'array'],
            // A garment from the list, or a name the shop typed under "Other garments" (checked by SUTURA, like a design's).
            'garment_types.*' => ['string', 'max:100'],
            'capabilities' => ['nullable', 'array'],
            'capabilities.*' => ['string', Rule::in($allowedCaps)],
            'base_price' => ['nullable', 'numeric', 'min:0'],
            'sale_price' => ['nullable', 'numeric', 'min:0'],
            'sale_starts_at' => ['nullable', 'date'],
            'sale_ends_at' => ['nullable', 'date', 'after_or_equal:sale_starts_at'],
            'estimated_days' => ['nullable', 'integer', 'min:1'],
            'estimated_days_max' => ['nullable', 'integer', 'min:1', 'gt:estimated_days'],
            'min_order_qty' => ['nullable', 'integer', 'min:1'],
            'own_fabric_deduction' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            // Rush for this service: null = the shop's rule, false = no rush, true = its own fee, which then needs its amount.
            'rush_available' => ['nullable', 'boolean'],
            'rush_fee_mode' => ['nullable', 'required_if:rush_available,true', 'in:percent,per_piece'],
            'rush_fee_percent' => ['nullable', 'required_if:rush_fee_mode,percent', 'numeric', 'min:1', 'max:200'],
            'rush_fee_per_piece' => ['nullable', 'required_if:rush_fee_mode,per_piece', 'numeric', 'min:1', 'max:99999'],
            // Questions asked once per order. Older type names (dropdown, short_text) are accepted and saved as the
            // current ones by the model (App\Support\ServiceQuestions); a missing id is made from the label.
            'custom_fields' => ['nullable', 'array', 'max:20'],
            'custom_fields.*.id' => ['nullable', 'string', 'max:64'],
            'custom_fields.*.label' => ['nullable', 'string', 'max:120'],
            'custom_fields.*.type' => ['nullable', 'string', 'max:30'],
            'custom_fields.*.required' => ['nullable', 'boolean'],
            'custom_fields.*.options' => ['nullable', 'array', 'max:30'],
            'custom_fields.*.options.*' => ['nullable', 'string', 'max:100'],
            'roster_fields' => ['nullable', 'array', 'max:10'],
            'roster_fields.*.id' => ['required_with:roster_fields', 'string', 'max:64'],
            // Sewing only: a printing detail (Jersey Number, Nickname, Position) is not a column SUTURA asks.
            'roster_fields.*.label' => ['required_with:roster_fields', 'string', 'max:60', function (string $attribute, mixed $value, \Closure $fail) {
                if (\App\Support\SewingOnly::isPrintingColumn(is_string($value) ? $value : null)) {
                    $fail("\"{$value}\" is a printing detail. SUTURA covers sewing only, so ask for things like Department or Section instead.");
                }
            }],
            'roster_fields.*.type' => ['required_with:roster_fields', 'in:text,number,select'],
            'roster_fields.*.required' => ['nullable', 'boolean'],
            'roster_fields.*.options' => ['nullable', 'array', 'max:30'],
            'roster_fields.*.options.*' => ['nullable', 'string', 'max:100'],
            'pricing_tiers' => ['nullable', 'array'],
            // Extras the customer can add (name + price per piece), and the body measurements an order asks for.
            'add_ons' => ['nullable', 'array', 'max:20'],
            'add_ons.*.label' => ['required', 'string', 'max:60', 'distinct'],
            'add_ons.*.amount' => ['required', 'numeric', 'min:0', 'max:9999999'],
            ...\App\Support\MeasurementTemplates::rules(),
            'pricing_tiers.*.label' => ['required', 'string', 'max:100'],
            'pricing_tiers.*.amount' => ['nullable', 'numeric', 'min:0'],
            // What an option covers and what one ordered unit is: two separate settings (null = not configured, the legacy behaviour).
            'pricing_tiers.*.covers' => ['nullable', Rule::in(ServicePricing::COVERS)],
            'pricing_tiers.*.sold_as' => ['nullable', Rule::in(ServicePricing::SOLD_AS)],
            'is_active' => ['sometimes', 'boolean'],
            // Lifecycle (S2): archiving is DELETE, restoring is POST .../restore, so they are not set here.
            'status' => ['sometimes', Rule::in([Service::STATUS_DRAFT, Service::STATUS_PUBLISHED, Service::STATUS_UNPUBLISHED])],
            'price_display' => ['sometimes', Rule::in(Service::PRICE_DISPLAYS)],
            'image_url' => ['nullable', 'string', 'max:2048'],
            'size_chart_image_url' => ['nullable', 'string', 'max:2048'],
            'size_chart_image_urls' => ['nullable', 'array', 'max:10'],
            'size_chart_image_urls.*' => ['string', 'max:2048'],
            'size_chart_columns' => ['nullable', 'array'],
            'size_chart_columns.*' => ['string', 'max:100'],
            'size_chart_rows' => ['nullable', 'array'],
            'size_chart_rows.*.size' => ['required_with:size_chart_rows', 'string', 'max:100'],
            'size_chart_rows.*.values' => ['nullable', 'array'],
            'size_chart_rows.*.values.*' => ['nullable', 'string', 'max:100'],
            'standard_size_chart' => ['nullable', 'array'],
            'size_guide' => ['nullable', 'array'],
            'size_guide.diagram_mode' => ['nullable', Rule::in(['system', 'shop', 'both'])],
        ];
    }
}
