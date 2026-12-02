<?php

namespace App\Http\Requests\Store;

use App\Models\JobOrder;
use App\Rules\SafeLink;
use App\Support\RosterMeasurementRules;
use App\Support\StandardSizeCharts;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The shape of a customer's online order (POST /stores/{store}/service-orders). The shop's own rules for the order
 * are checked after this, in App\Support\ServiceOrderIntake. Any signed-in customer may send it (route group).
 */
class PlaceServiceOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $store = $this->route('store');

        return [
            'service_id' => 'required|integer',
            // A combo package ordered as one set: service_id is one of its services
            // (its questions and sizing are used); the price is the bundle price.
            'service_package_id' => 'nullable|integer',
            // Contact numbers are canonicalized below; this accepts Philippine
            // 09/+63/63 forms and valid international or domestic numbers.
            'contact_phone' => ['required', 'string', 'max:30', function (string $attribute, mixed $value, \Closure $fail) {
                if (\App\Support\PhoneNumber::normalize((string) $value) === null) {
                    $fail('Enter a valid contact number, for example 0917 123 4567.');
                }
            }],
            'store_branch_id' => 'nullable|integer',

            // individual = for one person; bulk = a Group order (a name and a size per person, see 'roster').
            'order_mode' => 'required|in:individual,bulk',
            // How the shop gets one person's sizes: saved profile, a chart size, their own numbers, or the shop measures.
            'measurement_source' => 'nullable|in:saved,standard,own,shop',
            // The fit one person is cut for (Men's / Ladies' / Kids); optional, describes the garment, not the person.
            'cut' => ['nullable', 'string', Rule::in(StandardSizeCharts::CUTS)],
            'measurement_id' => 'nullable|integer',
            // A design of this shop picked as the style to follow (its photo becomes the first reference).
            'catalog_item_id' => 'nullable|integer',
            'individual_measurements' => 'nullable|array',
            'individual_measurements.unit' => 'nullable|in:in,cm',
            'individual_measurements.*' => 'nullable',
            // What the person gets (top, bottom or both): asked first, before any size, whenever the service needs sizing.
            'measure_area' => 'nullable|in:top,bottom,both',
            // The sleeve length, when the service offers two or more (measurement_config.sleeve_styles).
            'sleeve_style' => ['nullable', Rule::in(\App\Support\MeasurementTemplates::SLEEVE_STYLES)],
            // Extras from the service's own list, by name (priced on the server, per piece).
            'add_ons' => 'nullable|array|max:20',
            'add_ons.*' => 'string|max:60',
            // A Group order: flat roster OR normalized recipients OR staged spreadsheet import (1,500+ capable).
            'roster' => 'nullable|array|max:2500',
            'roster.*.player_name' => 'required_with:roster|string|max:100',
            'roster.*.measure_area' => 'nullable|in:top,bottom,both,one_piece,other',
            'roster.*.garment_part' => 'nullable|in:top,bottom,both,one_piece,other',
            // This person's own option (Complete set / Blouse only...); empty = the order's option.
            'roster.*.pricing_id' => 'nullable|integer',
            'roster.*.qty' => 'nullable|integer|min:1|max:2500',
            'roster.*.quantity' => 'nullable|integer|min:1|max:2500',
            'roster.*.cut' => ['nullable', 'string', Rule::in(StandardSizeCharts::CUTS)],
            'roster.*.sizing_method' => 'nullable|in:standard,custom,saved,shop',
            'roster.*.measurement_id' => 'nullable|integer',
            'roster.*.size' => 'required_with:roster|string|max:50',
            'roster.*.bottom_size' => 'nullable|string|max:50',
            'roster.*.fit_metrics' => 'nullable|array',
            // The service's own list columns (Jersey Number, Position…), keyed by the column's label.
            'roster.*.extra' => 'nullable|array',
            'roster.*.extra.*' => 'nullable|string|max:100',
            // A number, optionally with its unit ("90 cm") when that one value was typed in the other unit.
            'roster.*.fit_metrics.*' => ['nullable', 'regex:/^\s*\d+(\.\d+)?\s*(in|cm)?\s*$/i'],
            'roster.*.notes' => 'nullable|string|max:500',
            'roster_unit' => 'nullable|in:in,cm',
            ...RosterMeasurementRules::normalizedPayloadRules($store->id),
            // A customer's order takes only the shop's four cuts, the same for one person, each garment and each person
            // (2026-12-01; the shop's own job form keeps its rules).
            'items.*.cut' => ['nullable', 'string', Rule::in(StandardSizeCharts::CUTS)],
            'recipients.*.cut' => ['nullable', 'string', Rule::in(StandardSizeCharts::CUTS)],
            'recipients.*.items.*.cut' => ['nullable', 'string', Rule::in(StandardSizeCharts::CUTS)],
            'team_name' => 'nullable|string|max:255',
            // Who will wear it when that is not the customer (a child, a relative): keeps their measurements apart from the customer's own.
            'wearer_name' => 'nullable|string|max:120',
            'measurement_sheets' => 'nullable|array|max:5',
            'measurement_sheets.*' => 'string|max:1000',

            'pricing_id' => 'nullable|integer',
            'size' => 'nullable|string|max:50',
            // The bottom's size when one person gets top & bottom ('size' is then the top's).
            'size_bottom' => 'nullable|string|max:50',
            'material_source' => ['required', Rule::in(JobOrder::MATERIAL_SOURCES)],
            'material_description' => 'nullable|string|max:500',
            'answers' => 'nullable|array',
            'answers.*' => 'nullable|string|max:500',
            'notes' => 'nullable|string|max:2000',
            'reference_images' => 'nullable|array|max:5',
            'reference_images.*' => 'string|max:1000',
            'reference_link' => ['nullable', 'string', 'max:500', new SafeLink],

            'quantity' => 'required_without_all:roster,recipients,items,roster_import_id|nullable|integer|min:1|max:5000',
            'rush_requested' => 'nullable|boolean',
            'needed_by' => 'nullable|date|after:today',
            // Only the customer's preference: nothing is paid with the request.
            // Older screens still send it; the shop's rule decides what is paid now (OrderRequirements::forOrder).
            'payment_term' => 'nullable|in:full,downpayment',
            // How they plan to pay once the shop confirms the price: GCash (proof sent from My Orders) or cash at the shop.
            'payment_method' => 'nullable|in:gcash,cash',
            // Paid up front by GCash only (team lead's rule): the shop's GCash account + the customer's receipt.
            'payment_method_id' => 'nullable|integer',
            'payment_receipt' => 'nullable|string|max:2048',
            'payment_reference' => 'nullable|string|max:255',
        ];
    }
}
