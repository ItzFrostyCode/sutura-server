<?php

namespace App\Support;

use App\Models\CatalogItem;
use App\Models\JobOrder;
use App\Models\Measurement;
use App\Models\OrderRosterImport;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Service;
use App\Models\ServicePackage;
use App\Models\ServicePricing;
use App\Models\Store;
use App\Models\StoreBranch;
use App\Notifications\NewJobOrderNotification;
use App\Notifications\PaymentReceivedNotification;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * A customer's online order for one service or combo set (POST /stores/{store}/service-orders,
 * CustomerJobOrderController::serviceOrder). The request's shape is checked first by PlaceServiceOrderRequest.
 *
 * check() runs the shop's rules in this order and stops at the first problem, answering with the JSON the order
 * form reads (success false, message, errors):
 *
 *    1. service        the service (and combo set) can be ordered online; repairs use their own form
 *    2. fabric         who supplies the fabric (Service::fabricRule)
 *    3. option         the price option picked, and what it covers
 *    4. measurements   the service's measurement setup, the numbers typed for one person, each line's numbers
 *    5. group order    a spreadsheet import, a list of people, size lines or the older roster; the size counts
 *    6. sizing         whether a size is asked, and which
 *    7. quantity       pieces, the 5,000 cap and the service's minimum
 *    8. answers        the service's own questions
 *    9. branch         the branch, the saved measurement profile and the design picked
 *   10. price          price lines, add-ons, own fabric, rush and the total
 *   11. payment        what is paid now, by GCash, with the receipt
 *
 * place() then saves the order, the GCash payment sent with it, its people / lines and measurement profiles, and
 * tells the shop. The order form works the price out the same way (sutura-client orderLines.ts unitFor and
 * orderMath.ts): change both together.
 */
final class ServiceOrderIntake
{
    /** The validated request. measure_area, size, size_bottom and each line's metrics are rewritten on the way. */
    private array $v;

    private Service $service;

    private ?ServicePackage $package = null;

    // 3. The price option and what it covers.
    private ?ServicePricing $pricing = null;

    private array $optionSnapshot = [];

    // 4. The service's measurement setup and one person's numbers.
    private array $measureConfig = [];

    private bool $configured = false;

    private ?string $source = null;

    private ?string $area = null;

    private bool $areaLocked = false;

    private ?array $measurements = null;

    // 5. A group order, or an order sent as lines.
    private ?array $roster = null;

    private array $rowPricings = [];

    private ?OrderRosterImport $stagedImport = null;

    private ?array $preparedNormalized = null;

    private bool $usingStructuredOrder = false;

    private ?array $sizeBreakdown = null;

    private ?array $sizeBreakdownBottom = null;

    // 6–9. Sizing, quantity, answers, branch, saved profile and design.
    private ?string $standardSize = null;

    private int $quantity = 1;

    private array $answers = [];

    private ?StoreBranch $branch = null;

    private mixed $measurementId = null;

    private ?CatalogItem $design = null;

    // 10. The price.
    private array $priceLines = [];

    private array $addOns = [];

    private float $addOnTotal = 0.0;

    private float $fabricDeduction = 0.0;

    private ?float $unitPrice = null;

    private bool $rush = false;

    private float $rushFee = 0.0;

    private float $totalAmount = 0.0;

    // 11. What is paid now.
    private array $requirements = [];

    private float $amountDue = 0.0;

    private ?PaymentMethod $gcash = null;

    public function __construct(private readonly Store $store, private readonly int $customerId, array $validated)
    {
        $this->v = $validated;
    }

    /** Runs every rule in order: null when the order can be placed, else the answer for the first problem. */
    public function check(): ?JsonResponse
    {
        return $this->findService()
            ?? $this->checkFabric()
            ?? $this->pickOption()
            ?? $this->readMeasurementSetup()
            ?? $this->checkTypedMeasurements()
            ?? $this->checkLineMeasurements()
            ?? $this->readGroupOrder()
            ?? $this->checkSizing()
            ?? $this->countPieces()
            ?? $this->checkMinimum()
            ?? $this->collectAnswers()
            ?? $this->findBranch()
            ?? $this->findSavedProfile()
            ?? $this->findDesign()
            ?? $this->price()
            ?? $this->checkPayment();
    }

    /** Saves the order check() passed: the job order and its GCash payment, its lines and profiles; tells the shop. */
    public function place(): JobOrder
    {
        $data = $this->orderData();
        $orderNumber = OrderNumber::next($this->store->id);

        $jobOrder = DB::transaction(function () use ($orderNumber, $data) {
            $jobOrder = $this->store->jobOrders()->create($this->jobOrderFields($orderNumber, $data));

            // Same record as "Send payment proof" on My Orders: pending until the shop verifies the receipt.
            if ($this->gcash) {
                $jobOrder->payments()->create([
                    'amount' => $this->amountDue,
                    'payment_method' => 'gcash',
                    'source' => 'online',
                    'type' => Payment::inferType($jobOrder, $this->amountDue),
                    'payment_method_id' => $this->gcash->id,
                    'reference' => $this->v['payment_reference'] ?? null,
                    'recorded_by' => $this->customerId,
                    'receipt_path' => $this->v['payment_receipt'],
                ]);
            }

            return $jobOrder;
        });

        $jobOrder->load(['customer:id,name', 'service']);

        // The customer lands in the shop's Client Book (never detached from the others).
        $this->store->customers()->syncWithoutDetaching([$this->customerId]);

        $this->saveLinesAndProfiles($jobOrder);
        // A one-person order gets one line too, so the size counts include it (its checks stay as before).
        JobOrderRosterService::itemizeSingleOrder($jobOrder, $this->store);
        $jobOrder->refresh();

        $this->notifyShop($jobOrder);

        return $jobOrder;
    }

    // ---------------------------------------------------------------- 1–3. Service, fabric, option

    /** 1. The service is this shop's and on sale; a combo set must include it; repairs use their own form. */
    private function findService(): ?JsonResponse
    {
        $service = Service::where('id', $this->v['service_id'])
            ->where('store_id', $this->store->id)
            ->where('is_active', true)
            ->with('pricing')
            ->first();

        if (! $service) {
            return $this->refuse(['message' => 'This service is not available to order right now.'], 404);
        }
        $this->service = $service;

        // A combo package ordered as one set: service_id is one of its services (its questions and sizing are used).
        if (! empty($this->v['service_package_id'])) {
            $this->package = ServicePackage::where('id', $this->v['service_package_id'])
                ->where('store_id', $this->store->id)
                ->where('is_active', true)
                ->with('services')
                ->first();
            if (! $this->package || ! $this->package->services->contains('id', $service->id)) {
                return $this->refuse(['message' => 'This package is not available to order right now.'], 404);
            }
        }

        if ($service->hasType(Service::TYPE_ALTERATION_REPAIR)) {
            return $this->refuse(['message' => 'Repairs use the repair request form instead.']);
        }

        return null;
    }

    /**
     * 2. Who supplies the fabric follows the service (Service::fabricRule): a combo set is one bundle price with the
     * shop's fabric; a labor-only service sews the customer's fabric; only a service that takes it may get it.
     */
    private function checkFabric(): ?JsonResponse
    {
        $fabric = $this->package ? ['accepts_own' => false, 'own_required' => false] : $this->service->fabricRule();
        if ($this->v['material_source'] === 'customer_supplied' && ! $fabric['accepts_own']) {
            return $this->refuse([
                'message' => "This service uses the shop's fabric. To bring your own, book an appointment with the shop.",
                'errors' => ['material_source' => ["This service uses the shop's fabric."]],
            ]);
        }
        if ($this->v['material_source'] !== 'customer_supplied' && $fabric['own_required']) {
            return $this->refuse([
                'message' => 'This service sews your own fabric. Choose "I\'ll bring my own fabric".',
                'errors' => ['material_source' => ['This service needs your own fabric.']],
            ]);
        }

        return null;
    }

    /**
     * 3. The price option. A service with several needs one picked (or one per line or person); a single one is
     * implied; a combo set has one bundle price, so its services' own options don't apply. What the option covers and
     * what one ordered unit is are read from the option on the server, never from what the client says. An option
     * with no coverage leaves the customer's own Top / Bottom choice as it was.
     */
    private function pickOption(): ?JsonResponse
    {
        $v = $this->v;
        $options = $this->service->pricing;
        $hasStructuredLines = ! empty($v['items'])
            || ! empty($v['recipients'])
            || ! empty($v['roster_import_id'])
            || (! empty($v['roster']) && collect($v['roster'])->every(fn ($r) => ! empty($r['pricing_id'])));

        if (! $this->package) {
            if (! empty($v['pricing_id'])) {
                $this->pricing = $options->firstWhere('id', (int) $v['pricing_id']);
                if (! $this->pricing) {
                    return $this->refuse(['message' => 'That option is no longer offered. Please pick another.']);
                }
            } elseif ($options->count() === 1) {
                $this->pricing = $options->first();
            } elseif ($options->count() > 1 && ! $hasStructuredLines) {
                return $this->refuse([
                    'message' => 'Please choose an option for this service.',
                    'errors' => ['pricing_id' => ['Choose an option.']],
                ]);
            }
        }

        $this->optionSnapshot = $this->pricing ? $this->pricing->snapshot() : [];
        if ($options->count() <= 1) {
            unset($this->optionSnapshot['option']); // a single option is implied: the order shows no option name, as before
        }
        if ($this->coversPart($this->pricing)) {
            $this->v['measure_area'] = $this->pricing->covers;
        }

        return null;
    }

    // ---------------------------------------------------------------- 4. Measurements

    /**
     * 4a. The service decides the measurements (2026-11-29): the customer picks the service, never Top / Bottom / Set.
     * A combo set asks for what all of its services ask for together. Only a config the shop saved is enforced; a
     * service not set up yet keeps working as before (its worked-out config asks for nothing new). How the customer
     * gives their size must be one the shop offers on this service.
     */
    private function readMeasurementSetup(): ?JsonResponse
    {
        $this->measureConfig = $this->package
            ? MeasurementTemplates::combine($this->package->services->map(fn ($s) => MeasurementTemplates::forService($s->loadMissing('pricing')))->all())
            : MeasurementTemplates::forService($this->service);
        $this->configured = $this->package
            ? $this->package->services->contains(fn ($s) => is_array($s->measurement_config))
            : is_array($this->service->measurement_config);
        if ($this->profiled() && ! $this->coversPart($this->pricing)) {
            $this->v['measure_area'] = MeasurementTemplates::areaFor($this->measureConfig['profile']);
        }

        $this->source = $this->v['measurement_source'] ?? null;
        if ($this->profiled() && $this->v['order_mode'] === 'individual') {
            if ($this->source === 'standard' && ! in_array('standard', $this->measureConfig['sizing'], true)) {
                return $this->refuse(['message' => 'This service is made to your measurements only.', 'errors' => ['measurement_source' => ['Give your measurements for this service.']]]);
            }
            if (in_array($this->source, ['own', 'saved', 'shop'], true) && ! in_array('custom', $this->measureConfig['sizing'], true)) {
                return $this->refuse(['message' => 'This service comes in standard sizes only. Choose your size.', 'errors' => ['measurement_source' => ['Choose a standard size.']]]);
            }
        }
        if (! empty($this->v['sleeve_style']) && ! in_array($this->v['sleeve_style'], $this->measureConfig['sleeve_styles'], true)) {
            return $this->refuse(['message' => 'That sleeve length is not offered for this service.', 'errors' => ['sleeve_style' => ['Pick one of the sleeve lengths offered.']]]);
        }

        return null;
    }

    /**
     * 4b. The numbers typed for one person: only measurement fields of the covered part, each a plain number (inches up
     * to 80, centimeters up to 200, like the order form). Every measurement the shop marked required must be there
     * when the customer gives their own; a saved profile, a standard size or the shop measuring need none typed.
     */
    private function checkTypedMeasurements(): ?JsonResponse
    {
        // The service decides first whether any body sizing is asked at all (checkSizing); the typed points only ever
        // come from the covered part.
        $this->area = $this->v['measure_area'] ?? null;
        // An option that says what it covers decides it for everyone on a group order; otherwise each person may differ.
        $this->areaLocked = $this->coversPart($this->pricing);
        // Every measurement of the part (2026-12-01): the configured ones, the ones the order form asks by default
        // (top_length, pants_length, thigh, leg_opening, armhole…) and the ones added with "Add a measurement", plus the
        // old "length". Before, a service with no saved config kept only 8 keys and dropped top_length / pants_length.
        $allowedPoints = MeasurementTemplates::orderKeys($this->profiled()
            ? $this->measureConfig['profile']
            : MeasurementTemplates::profileForPart($this->area));

        $individual = $this->v['order_mode'] === 'individual';
        if ($individual && ! empty($this->v['individual_measurements'])) {
            $typed = MeasurementTemplates::cleanOrderMetrics($this->v['individual_measurements'], $allowedPoints);
            if ($typed['bad_key'] !== null) {
                return $this->refuse([
                    'message' => "Measurements must be above 0 and at most {$typed['max']} {$typed['unit']}.",
                    'errors' => ["individual_measurements.{$typed['bad_key']}" => ["Enter a number from 0 to {$typed['max']}."]],
                ]);
            }
            $this->measurements = $typed['metrics'];
        }

        if ($individual && $this->source === 'own' && $this->profiled()) {
            foreach ($this->measureConfig['fields'] as $key => $rule) {
                if ($rule === 'required' && ! isset($this->measurements[$key])) {
                    $label = ucfirst(str_replace('_', ' ', $key));

                    return $this->refuse([
                        'message' => "Enter your {$label} measurement. This service needs it.",
                        'errors' => ["individual_measurements.$key" => ["Enter your {$label}."]],
                    ]);
                }
            }
        }

        return null;
    }

    /**
     * 4c. Each garment of a mixed order (and each person's garments) is checked like one person's numbers: the part's
     * keys only, each a number within the unit's limit. Before, any key and any text was kept as it came.
     */
    private function checkLineMeasurements(): ?JsonResponse
    {
        $lineSets = [];
        foreach ((array) ($this->v['items'] ?? []) as $i => $line) {
            $lineSets["items.$i"] = $line;
        }
        foreach ((array) ($this->v['recipients'] ?? []) as $r => $person) {
            foreach ((array) ($person['items'] ?? []) as $i => $line) {
                $lineSets["recipients.$r.items.$i"] = $line;
            }
        }

        foreach ($lineSets as $path => $line) {
            if (! is_array($line) || ! is_array($line['metrics'] ?? null)) {
                continue;
            }
            $typed = MeasurementTemplates::cleanOrderMetrics(
                $line['metrics'],
                MeasurementTemplates::orderKeys(MeasurementTemplates::profileForPart($line['garment_part'] ?? $line['measure_area'] ?? null)),
            );
            if ($typed['bad_key'] !== null) {
                return $this->refuse([
                    'message' => "Measurements must be above 0 and at most {$typed['max']} {$typed['unit']}.",
                    'errors' => ["$path.metrics.{$typed['bad_key']}" => ["Enter a number from 0 to {$typed['max']}."]],
                ]);
            }
            data_set($this->v, "$path.metrics", $typed['metrics']);
        }

        return null;
    }

    // ---------------------------------------------------------------- 5. Group order

    /**
     * 5. A group order: only for a service that takes them, with at least the shop's group minimum. It comes as a
     * spreadsheet import, a list of people, size lines without names, or the older flat roster. The size counts the
     * shop cuts by are worked out from the rows, never typed separately. One person's order may also come as lines.
     */
    private function readGroupOrder(): ?JsonResponse
    {
        // A team / uniform service sold by the batch (its only order type is bulk) takes group orders only.
        if ($this->v['order_mode'] === 'individual' && $this->service->service_types === [Service::TYPE_BULK_SUBLIMATION]) {
            return $this->refuse(['message' => 'This service is for group orders: list each person with their size.']);
        }

        if ($this->v['order_mode'] === 'bulk') {
            // A service offers group orders when the shop ticked "Bulk orders"; its usual minimum is the group minimum.
            $groupMin = in_array('bulk_orders', (array) ($this->service->capabilities ?? []), true) ? max(2, (int) $this->service->min_order_qty) : 0;
            if ($groupMin < 2) {
                return $this->refuse(['message' => 'This service does not take group orders online. Order for one person, or message the shop.']);
            }

            return match (true) {
                ! empty($this->v['roster_import_id']) => $this->readImport($groupMin),
                ! empty($this->v['recipients']) => $this->readPeople($groupMin),
                ! empty($this->v['items']) => $this->readSizeLines($groupMin),
                default => $this->readRoster($groupMin),
            };
        }

        if (! empty($this->v['items'])) {
            if ($refusal = $this->prepareLines($this->v, true)) {
                return $refusal;
            }
            $this->usingStructuredOrder = true;
        }

        return null;
    }

    /** 5a. A spreadsheet the customer uploaded and checked earlier (RosterImportService::stageImport). */
    private function readImport(int $groupMin): ?JsonResponse
    {
        $this->stagedImport = OrderRosterImport::where('store_id', $this->store->id)
            ->where('user_id', $this->customerId)
            ->find((int) $this->v['roster_import_id']);
        if (! $this->stagedImport || $this->stagedImport->valid_rows < 1) {
            return $this->refuse(['message' => 'Imported roster batch has no valid rows.', 'errors' => ['roster_import_id' => ['Upload and validate a roster first.']]]);
        }
        if ($this->stagedImport->valid_rows < $groupMin) {
            return $this->refuse([
                'message' => "A group order of this service needs at least {$groupMin} people. Your import has {$this->stagedImport->valid_rows}.",
                'errors' => ['roster_import_id' => ["Add at least {$groupMin} people."]],
            ]);
        }
        $this->usingStructuredOrder = true;
        $this->sizeBreakdown = $this->stagedImport->summary['size_breakdown'] ?? null;

        return null;
    }

    /**
     * 5b. A list of people, each with their garments. The people live in job_order_recipients / job_order_items only
     * (2026-12-02): no copy in the order's JSON team list, so there is one place to count from.
     */
    private function readPeople(int $groupMin): ?JsonResponse
    {
        if (count($this->v['recipients']) < $groupMin) {
            return $this->refuse([
                'message' => "A group order of this service needs at least {$groupMin} people. You listed ".count($this->v['recipients']).'.',
                'errors' => ['recipients' => ["Add at least {$groupMin} people."]],
            ]);
        }
        if ($refusal = $this->prepareLines($this->v, true)) {
            return $refusal;
        }
        $this->usingStructuredOrder = true;

        return null;
    }

    /**
     * 5c. Sizes and quantities only (2026-12-02): how many of each size, without names. Each line is one size of one
     * cut (a set line has its top and bottom sizes); no person records are made. A line without a name takes a chart
     * size only, since there is no one to measure.
     */
    private function readSizeLines(int $groupMin): ?JsonResponse
    {
        $pieces = 0;
        foreach (array_values($this->v['items']) as $i => $line) {
            $pieces += max(1, (int) ($line['quantity'] ?? 1));
            $named = trim((string) ($line['wearer_name'] ?? '')) !== '';
            if (! $named && ($line['sizing_method'] ?? 'standard') !== 'standard') {
                return $this->refuse([
                    'message' => 'Line '.($i + 1).' needs a size from the shop\'s chart. Lines without names can\'t be measured; list the people instead.',
                    'errors' => ["items.$i.sizing_method" => ['Choose a size from the chart.']],
                ]);
            }
        }
        if ($pieces < $groupMin) {
            return $this->refuse([
                'message' => "A group order of this service needs at least {$groupMin}. Your lines add up to {$pieces}.",
                'errors' => ['items' => ["Add up to at least {$groupMin}."]],
            ]);
        }

        if ($refusal = $this->prepareLines($this->v, false)) {
            return $refusal;
        }
        foreach ($this->preparedNormalized['items'] as $i => $line) {
            $missing = trim((string) ($line['standard_size'] ?? '')) === ''
                || ($line['garment_part'] === 'both' && trim((string) ($line['standard_size_bottom'] ?? '')) === '');
            if ($line['recipient_idx'] === null && $missing) {
                return $this->refuse([
                    'message' => 'Line '.($i + 1).' is missing a size'.($line['garment_part'] === 'both' ? ' (a set needs its top and bottom size).' : '.'),
                    'errors' => ["items.$i.standard_size" => ['Choose a size.']],
                ]);
            }
        }
        $this->usingStructuredOrder = true;

        return null;
    }

    /** 5d. The older flat roster: one row per person with a name and a size (a chart size, or Custom Fit with numbers). */
    private function readRoster(int $groupMin): ?JsonResponse
    {
        $rows = array_values($this->v['roster'] ?? []);
        if (count($rows) < $groupMin) {
            return $this->refuse([
                'message' => "A group order of this service needs at least {$groupMin} people. You listed ".count($rows).'.',
                'errors' => ['roster' => ["Add at least {$groupMin} people."]],
            ]);
        }

        $roster = [];
        foreach ($rows as $i => $row) {
            $built = $this->rosterRow($i, $row);
            if ($built instanceof JsonResponse) {
                return $built;
            }
            $roster[] = $built;
        }
        $this->roster = $roster;
        $this->countRosterSizes();

        // The people are also kept as job_order_recipients / job_order_items. The cut may have come in a "Cut" column
        // (moved onto the row by rosterRow); the lines keep it too.
        return $this->prepareLines([...$this->v, 'roster' => array_map(
            fn ($row, $built) => array_merge($row, ['cut' => ($row['cut'] ?? null) ?: ($built['cut'] ?? null)]),
            $rows,
            $roster,
        )], true);
    }

    /** One roster row as the order keeps it, after its option, sizes and Custom Fit numbers are checked. */
    private function rosterRow(int $i, array $row): array|JsonResponse
    {
        $options = $this->service->pricing;
        $who = 'Person '.($i + 1).' ('.trim($row['player_name']).')';
        $rowPricing = $this->pricing;
        if (! empty($row['pricing_id'])) {
            $rowPricing = $options->firstWhere('id', (int) $row['pricing_id']);
            if (! $rowPricing) {
                return $this->refuse([
                    'message' => "{$who}: that option is no longer offered. Pick another.",
                    'errors' => ["roster.$i.pricing_id" => ['Pick another option.']],
                ]);
            }
        }
        $rowCovers = $this->coversPart($rowPricing) ? $rowPricing->covers : null;
        $rowArea = $rowCovers ?? ($this->areaLocked ? $this->area : (($row['measure_area'] ?? $row['garment_part'] ?? null) ?: $this->area));
        $this->rowPricings[$i] = $rowPricing;

        $top = trim((string) $row['size']);
        $bottom = trim((string) ($row['bottom_size'] ?? ''));
        if ($rowArea === 'both' && $bottom === '') {
            return $this->refuse([
                'message' => "{$who} needs a bottom size too.",
                'errors' => ["roster.$i.bottom_size" => ['Choose the bottom size.']],
            ]);
        }

        $custom = $top === JobOrder::CUSTOM_SIZE || $bottom === JobOrder::CUSTOM_SIZE;
        $fit = $custom ? array_filter((array) ($row['fit_metrics'] ?? []), fn ($v) => $v !== null && $v !== '') : [];
        foreach ($fit as $point => $value) {
            $own = strtolower(trim(preg_replace('/^[\d.\s]+/', '', (string) $value)));
            $inCm = $own === 'cm' || ($own === '' && ($this->v['roster_unit'] ?? 'in') === 'cm');
            if ((float) $value <= 0 || (float) $value > ($inCm ? 200 : 80)) {
                return $this->refuse([
                    'message' => "{$who}: {$point} is {$value}, too big for ".($inCm ? 'centimeters (max 200).' : 'inches (max 80). Is it in cm?'),
                    'errors' => ["roster.$i.fit_metrics" => ['Check this measurement.']],
                ]);
            }
        }
        if ($custom && empty($row['measurement_id']) && $fit === []) {
            return $this->refuse([
                'message' => "{$who} is Custom Fit: add their measurements.",
                'errors' => ["roster.$i.fit_metrics" => ['Add the measurements.']],
            ]);
        }

        $columns = $this->rosterColumns((array) ($row['extra'] ?? []));
        $rowQty = max(1, (int) ($row['qty'] ?? $row['quantity'] ?? 1));
        $named = $rowPricing && $options->count() > 1;

        return array_filter([
            'player_name' => trim($row['player_name']),
            ...$columns,
            'option' => $named ? $rowPricing->label : null,
            'sold_as' => $named ? $rowPricing->sold_as : null,
            'pricing_id' => $rowPricing?->id,
            'qty' => $rowQty > 1 ? $rowQty : null,
            'cut' => $row['cut'] ?? ($columns['cut'] ?? null),
            'sizing_method' => $row['sizing_method'] ?? null,
            'measurement_id' => $row['measurement_id'] ?? null,
            'notes' => $row['notes'] ?? null,
            'measure_area' => $rowArea,
            'size' => $top,
            'bottom_size' => $rowArea === 'both' ? $bottom : null,
            'fit_metrics' => $fit ?: null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** The service's own list columns (Jersey Number, Position…) under the keys the order keeps. Sewing only. */
    private function rosterColumns(array $extra): array
    {
        $columns = [];
        foreach ($extra as $label => $value) {
            $value = trim((string) $value);
            // Sewing only: printing details sent by an older screen are not kept.
            if ($value === '' || SewingOnly::isPrintingColumn((string) $label)) {
                continue;
            }
            $key = match (strtolower(trim((string) $label))) {
                'jersey number', 'number', 'jersey no.', 'jersey no' => 'number',
                'position', 'role', 'role / position' => 'position',
                'nickname', 'name on jersey', 'print name' => 'print_name',
                'cut' => 'cut',
                default => (string) $label,
            };
            $columns[$key] = $value;
        }

        return $columns;
    }

    /** The roster's size counts the shop cuts by: the tops (or everything), and the bottoms when both are made. */
    private function countRosterSizes(): void
    {
        $roster = collect($this->roster);
        $this->sizeBreakdown = $roster->filter(fn ($r) => ($r['measure_area'] ?? 'top') !== 'bottom')->countBy('size')->all()
            ?: $roster->countBy('size')->all();
        $bottoms = $roster->filter(fn ($r) => in_array($r['measure_area'] ?? null, ['bottom', 'both'], true))
            ->map(fn ($r) => $r['measure_area'] === 'both' ? $r['bottom_size'] : $r['size']);
        if ($bottoms->isNotEmpty() && $roster->contains(fn ($r) => ($r['measure_area'] ?? null) !== 'bottom')) {
            $this->sizeBreakdownBottom = $bottoms->countBy()->all();
        }
    }

    /** People / lines normalized for job_order_recipients / job_order_items (JobOrderRosterService::prepare). */
    private function prepareLines(array $input, bool $saveProfiles): ?JsonResponse
    {
        $this->preparedNormalized = JobOrderRosterService::prepare(
            $this->service,
            $this->store,
            $this->customerId,
            $input,
            $this->pricing,
            'customer',
            $saveProfiles,
            true,
        );
        if ($this->preparedNormalized['error_message'] !== null) {
            return $this->refuse(['message' => $this->preparedNormalized['error_message'], 'errors' => $this->preparedNormalized['errors']]);
        }

        return null;
    }

    // ---------------------------------------------------------------- 6–9. Sizing, quantity, answers, branch

    /**
     * 6. Sizing, in order: (1) a service that needs no body measurements asks nothing about sizing, whatever was sent;
     * (2) otherwise what the person gets (top / bottom / both) comes first; (3) then, for one person, a top & bottom
     * standard size needs both sizes. A service with a size chart (jerseys, uniforms) always asks for a size, even when
     * it takes no body measurements; then only chart sizes count. A service whose shop saved its Measurements setting
     * follows it; one not set up yet follows its older measurement requirement. Payment never depends on any of this.
     */
    private function checkSizing(): ?JsonResponse
    {
        $bodyMeasured = $this->configured
            ? $this->measureConfig['profile'] !== 'none' && in_array('custom', (array) $this->measureConfig['sizing'], true)
            : OrderRequirements::resolve($this->store, [$this->service])['measurement_requirement'] !== 'none';
        $hasChart = ! empty($this->service->size_chart_rows) || ! empty($this->service->size_chart_image_url);
        $needsSizing = $bodyMeasured || $hasChart;
        if (! $bodyMeasured) {
            $this->measurements = null;
        }

        if ($needsSizing && ! $bodyMeasured && $this->roster === null && ! $this->usingStructuredOrder && empty($this->v['size'])) {
            return $this->refuse([
                'message' => 'Choose a size from the size chart.',
                'errors' => ['size' => ['Choose a size.']],
            ]);
        }
        if (! $needsSizing && ! $this->usingStructuredOrder) {
            $this->area = null;
            $this->measurements = null;
            $this->v['size'] = $this->v['size_bottom'] = null;
            $this->sizeBreakdownBottom = null;
        } elseif (! $this->usingStructuredOrder) {
            if (! $this->area) {
                return $this->refuse([
                    'message' => 'Choose what you are ordering first: Top, Bottom or Top & Bottom.',
                    'errors' => ['measure_area' => ['Choose Top, Bottom or Top & Bottom.']],
                ]);
            }
            if (! $this->sizeBreakdown && $this->area === 'both' && ! empty($this->v['size']) && empty($this->v['size_bottom'])) {
                return $this->refuse([
                    'message' => 'Choose the bottom size too.',
                    'errors' => ['size_bottom' => ['Choose the bottom size.']],
                ]);
            }
        }

        // One line for the shop to read: "M", or "M / L" when the top and the bottom differ.
        $this->standardSize = $this->sizeBreakdown ? null : ($this->area === 'both'
            ? (trim(($this->v['size'] ?? '').' / '.($this->v['size_bottom'] ?? ''), ' /') ?: null)
            : ($this->v['size'] ?? null));

        return null;
    }

    /** 7a. Pieces ordered, from whichever shape the order took; online orders stop at 5,000 a batch. */
    private function countPieces(): ?JsonResponse
    {
        if ($this->stagedImport) {
            $this->quantity = max(1, (int) ($this->stagedImport->summary['ordered_quantity'] ?? $this->stagedImport->valid_rows));
        } elseif ($this->hasPreparedLines()) {
            $this->quantity = max(1, array_sum(array_column($this->preparedNormalized['items'], 'quantity')));
        } elseif ($this->roster !== null) {
            $this->quantity = JobOrder::rosterPieces($this->roster);
        } else {
            $this->quantity = max(1, (int) ($this->v['quantity'] ?? 1));
        }

        if ($this->quantity > 5000) {
            return $this->refuse(['message' => 'Online orders are capped at 5,000 units per batch. Message the shop to split larger runs.']);
        }

        return null;
    }

    /** 7b. One person's order must reach the service's minimum, in pieces (a set counts as 2). Combo sets are exempt. */
    private function checkMinimum(): ?JsonResponse
    {
        if ($this->v['order_mode'] !== 'individual' || $this->package || (int) $this->service->min_order_qty <= 1) {
            return null;
        }

        $individualPieces = 0;
        $items = (array) ($this->preparedNormalized['items'] ?? $this->v['items'] ?? []);
        if ($items !== []) {
            foreach ($items as $line) {
                $linePricingId = $line['service_pricing_id'] ?? $line['pricing_id'] ?? null;
                $lineOption = $this->pricing;
                if (! empty($linePricingId)) {
                    $lineOption = $this->service->pricing->firstWhere('id', (int) $linePricingId);
                    if (! $lineOption) {
                        return $this->refuse(['message' => 'That option is no longer offered. Please pick another.']);
                    }
                }
                if (! $lineOption && $this->service->pricing->count() > 1) {
                    return $this->refuse(['message' => 'Please choose an option for every item in this order.']);
                }
                $piecesPerUnit = $lineOption?->sold_as === 'set' ? 2 : 1;
                $individualPieces += max(1, (int) ($line['quantity'] ?? 1)) * $piecesPerUnit;
            }
        } else {
            $piecesPerUnit = $this->pricing?->sold_as === 'set' ? 2 : 1;
            $individualPieces = $this->quantity * $piecesPerUnit;
        }

        $minimum = (int) $this->service->min_order_qty;
        if ($individualPieces < $minimum) {
            return $this->refuse([
                'code' => 'below_minimum',
                'minimum' => $minimum,
                'quantity' => $individualPieces,
                'message' => "This service requires a minimum order of {$minimum} pieces. This order has {$individualPieces}.",
            ]);
        }

        return null;
    }

    /**
     * 8. Required service questions must be answered, and only known questions are kept, keyed by the question's
     * label like booking answers (the job form pre-fills from them).
     */
    private function collectAnswers(): ?JsonResponse
    {
        $missing = [];
        foreach ($this->service->custom_fields ?? [] as $field) {
            $label = trim((string) ($field['label'] ?? ''));
            if ($label === '') {
                continue;
            }
            $value = trim((string) ($this->v['answers'][$label] ?? ''));
            if ($value !== '') {
                $this->answers[$label] = $value;
            } elseif (! empty($field['required']) && ($field['type'] ?? '') !== 'checkbox') {
                $missing[] = $label;
            }
        }
        if ($missing) {
            return $this->refuse([
                'message' => 'Please answer: '.implode(', ', $missing).'.',
                'errors' => ['answers' => ['Some required questions are unanswered.']],
            ]);
        }

        return null;
    }

    /** 9a. The branch picked must be taking orders; with none picked, the main branch (or any live one). */
    private function findBranch(): ?JsonResponse
    {
        $picked = ! empty($this->v['store_branch_id']);
        $this->branch = $picked
            ? $this->store->branches()->live()->where('id', $this->v['store_branch_id'])->first()
            : null;
        if ($picked && ! $this->branch) {
            return $this->refuse(['message' => 'That branch is not taking orders right now.']);
        }
        $this->branch ??= $this->store->branches()->live()->where('is_main', true)->first()
            ?? $this->store->branches()->live()->first();

        return null;
    }

    /** 9b. A saved measurement profile must be this customer's, at this shop. */
    private function findSavedProfile(): ?JsonResponse
    {
        if (empty($this->v['measurement_id'])) {
            return null;
        }
        $this->measurementId = Measurement::where('id', $this->v['measurement_id'])
            ->where('store_id', $this->store->id)
            ->where('customer_id', $this->customerId)
            ->value('id');
        if (! $this->measurementId) {
            return $this->refuse(['message' => 'That measurement record is not on file with this shop.']);
        }

        return null;
    }

    /** 9c. A design picked as the style: listed, this shop's, and for this service (or for no service). */
    private function findDesign(): ?JsonResponse
    {
        if (empty($this->v['catalog_item_id'])) {
            return null;
        }
        $this->design = CatalogItem::where('id', $this->v['catalog_item_id'])->where('store_id', $this->store->id)
            ->where(fn ($q) => $q->whereNull('service_id')->orWhere('service_id', $this->service->id))
            ->listed()->with('images')->first();
        if (! $this->design) {
            return $this->refuse(['message' => 'That design is no longer offered. Pick another, or add your own reference.']);
        }

        return null;
    }

    // ---------------------------------------------------------------- 10. Price

    /**
     * 10. The bill. A combo set is one set at its bundle price (or what its services add up to when the shop left it
     * blank); its services' own options, a design's price and the own-fabric deduction don't apply.
     */
    private function price(): ?JsonResponse
    {
        $this->priceLines = $this->linesFromOrder();
        if ($refusal = $this->pickAddOns()) {
            return $refusal;
        }
        if ($this->package) {
            $this->priceLines = [['label' => $this->package->name, 'unit' => $this->package->effectiveBundlePrice(), 'qty' => $this->quantity]];
        }
        $this->totalUp();

        return null;
    }

    /**
     * The bill as lines, summed across the import / lines / roster when present, else one line for one person. The
     * price of one of an option: the option's own price, else the service's (a running discount takes the same % off
     * both); a picked design then replaces it, adds to it or asks for a quote (orderLines.ts unitFor does the same).
     */
    private function linesFromOrder(): array
    {
        $service = $this->service;
        $dp = $this->design ? DesignPricing::resolve($this->design, $service) : null;
        $unitOf = function (?ServicePricing $p) use ($service, $dp): float {
            $unit = $p && $p->amount !== null ? $service->discountedAmount((float) $p->amount) : (float) $service->effectivePrice();

            return match (true) {
                $dp === null => $unit,
                (bool) $dp['needs_quote'] => 0.0,
                $dp['mode'] === 'set' => (float) ($dp['amount'] ?? $unit),
                $dp['mode'] === 'extra' => $unit + (float) ($dp['extra_charge'] ?? 0),
                default => $unit,
            };
        };

        $lines = [];
        $add = function (?ServicePricing $p, $label, int $qty) use (&$lines, $unitOf): void {
            $unit = $unitOf($p);
            $key = $label.'|'.$unit;
            $lines[$key] ??= ['label' => $label, 'unit' => $unit, 'qty' => 0];
            $lines[$key]['qty'] += $qty;
        };
        $options = $service->pricing->keyBy('id');

        if ($this->stagedImport) {
            foreach ((array) ($this->stagedImport->staged_rows ?? []) as $sRec) {
                foreach ((array) ($sRec['items'] ?? []) as $sItem) {
                    $p = ! empty($sItem['pricing_id']) ? $options->get((int) $sItem['pricing_id']) : $this->pricing;
                    $add($p, $p?->label ?? ($sItem['option_label'] ?: $service->name), max(1, (int) ($sItem['quantity'] ?? 1)));
                }
            }
        } elseif ($this->hasPreparedLines()) {
            foreach ($this->preparedNormalized['items'] as $nItem) {
                $p = ! empty($nItem['service_pricing_id']) ? $options->get((int) $nItem['service_pricing_id']) : $this->pricing;
                $add($p, $p?->label ?? ($nItem['option_label'] ?: $service->name), max(1, (int) ($nItem['quantity'] ?? 1)));
            }
        } elseif ($this->roster !== null) {
            foreach (array_keys($this->roster) as $i) {
                $p = $this->rowPricings[$i] ?? $this->pricing;
                $add($p, $p?->label ?? $service->name, max(1, (int) ($this->roster[$i]['qty'] ?? 1)));
            }
        } else {
            return [['label' => $this->pricing?->label ?? $service->name, 'unit' => $unitOf($this->pricing), 'qty' => $this->quantity]];
        }

        return array_values($lines);
    }

    /** Add-ons ticked from the service's own list, by name (a name not on the list is refused), priced per piece. */
    private function pickAddOns(): ?JsonResponse
    {
        if ($this->package || empty($this->v['add_ons'])) {
            return null;
        }
        $offered = collect((array) ($this->service->add_ons ?? []))->keyBy('label');
        foreach (array_unique($this->v['add_ons']) as $label) {
            $offer = $offered->get($label);
            if (! $offer) {
                return $this->refuse(['message' => "\"{$label}\" is no longer offered. Untick it and try again.", 'errors' => ['add_ons' => ['That add-on is no longer offered.']]]);
            }
            $this->addOns[] = ['label' => $offer['label'], 'amount' => round((float) $offer['amount'], 2)];
        }

        return null;
    }

    /**
     * The total. A line with no price (a quoted design, an option priced at quotation) leaves the whole order for the
     * shop to price. Own fabric: the service's per-piece deduction comes off each piece (never below 0). Add-ons are
     * charged for every piece (Lining +₱200 on 3 pieces = ₱600). Rush follows the service's own rush rule when it has
     * one, else the shop's, and is added now so the customer sees the same number here, on the quotation and on the
     * deposit; the shop can still decline rush or change it while quoting.
     */
    private function totalUp(): void
    {
        $lines = $this->priceLines;
        $quotedLine = collect($lines)->contains(fn ($l) => $l['unit'] <= 0);
        $fabricOff = ! $this->package && $this->v['material_source'] === 'customer_supplied' ? (float) ($this->service->own_fabric_deduction ?? 0) : 0.0;
        $this->fabricDeduction = $quotedLine ? 0.0 : round(array_sum(array_map(fn ($l) => min($fabricOff, $l['unit']) * $l['qty'], $lines)), 2);
        $subtotal = $quotedLine ? 0.0 : round(array_sum(array_map(fn ($l) => $l['unit'] * $l['qty'], $lines)) - $this->fabricDeduction, 2);
        $this->addOnTotal = $quotedLine ? 0.0 : round(array_sum(array_column($this->addOns, 'amount')) * $this->quantity, 2);
        $subtotal = round($subtotal + $this->addOnTotal, 2);

        $units = array_values(array_unique(array_map(fn ($l) => $l['unit'], $lines)));
        $this->unitPrice = count($units) === 1 ? $units[0] : null;

        $this->rush = ! empty($this->v['rush_requested']) && RushFee::available($this->store, $this->service);
        $this->rushFee = $this->rush ? RushFee::amount($this->store, $this->customerId, $subtotal, $this->quantity, $this->service) : 0.0;
        $this->totalAmount = round($subtotal + $this->rushFee, 2);
    }

    // ---------------------------------------------------------------- 11. Payment

    /**
     * 11. Paid when ordering (team lead's rule): the shop's rule asks for everything or the deposit share, by GCash
     * with the receipt; the shop verifies it like any other GCash payment. A combo uses its own requirements, a design
     * its own then its service's, else the shop's (the same chain JobOrder::booted snapshots). An order with no price
     * yet (a quoted design or option) asks for nothing now: the customer pays from My Orders once the shop prices it.
     */
    private function checkPayment(): ?JsonResponse
    {
        $this->requirements = OrderRequirements::forOrder($this->store, $this->package ? [$this->package] : [$this->design, $this->service], (bool) $this->rush);
        $this->amountDue = $this->totalAmount <= 0 ? 0.0 : ($this->requirements['payment_policy'] === 'full'
            ? $this->totalAmount
            : round($this->totalAmount * OrderRequirements::depositFraction($this->requirements['payment_policy'], $this->requirements['payment_policy_percent']), 2));

        $branch = $this->branch;
        $gcashAccounts = PaymentMethod::where('store_id', $this->store->id)
            ->where('is_active', true)
            ->where('kind', 'gcash')
            ->where(fn ($q) => $q->whereNull('store_branch_id')->when($branch, fn ($qq) => $qq->orWhere('store_branch_id', $branch->id)));

        if (! (clone $gcashAccounts)->exists()) {
            return $this->refuse([
                'message' => "You can't place this order yet. This shop hasn't set up a GCash account for payments.",
                'errors' => ['payment_method_id' => ['This shop has no GCash account yet.']],
            ]);
        }

        if ($this->amountDue > 0) {
            $this->gcash = ! empty($this->v['payment_method_id'])
                ? (clone $gcashAccounts)->where('id', $this->v['payment_method_id'])->first()
                : null;
            if (! $this->gcash) {
                return $this->refuse([
                    'message' => 'Pick the shop\'s GCash account you paid to.',
                    'errors' => ['payment_method_id' => ['Choose the GCash account.']],
                ]);
            }
            if (empty($this->v['payment_receipt'])) {
                return $this->refuse([
                    'message' => 'Upload a screenshot of your GCash receipt.',
                    'errors' => ['payment_receipt' => ['Upload your GCash receipt.']],
                ]);
            }
        }

        return null;
    }

    // ---------------------------------------------------------------- Saving

    /**
     * What the order keeps in custom_order_data, under the same keys as a walk-in order so the shop reads both alike.
     * standard_size is what OrderReadiness::measurementsRecorded() reads for "the shop has something to cut by"; a
     * group order keeps size_breakdown instead, and the shop signs the measurements off on the order page.
     */
    private function orderData(): array
    {
        $v = $this->v;
        $roster = $this->roster;
        $sheets = $this->sheets();
        $itemized = $this->stagedImport !== null || $this->hasPreparedLines();
        $grouped = $roster !== null || $this->stagedImport !== null || ! empty($v['recipients']);
        $addOns = $this->addOns;

        $data = array_filter([
            ...$this->answers,
            'contact_phone' => PhoneNumber::normalize($v['contact_phone']),
            'individual_measurements' => $this->measurements,
            'size_breakdown' => $this->sizeBreakdown,
            'measurement_sheets' => $sheets ?: null,
            'team_name' => $grouped ? (trim((string) ($v['team_name'] ?? '')) ?: null) : null,
            // An order with lines keeps its people in job_order_items only; the JSON team list is for orders without.
            'team_roster' => ($roster !== null && count($roster) <= 100 && ! $itemized) ? $roster : null,
            'people_count' => $this->stagedImport ? $this->stagedImport->valid_rows : ($roster !== null ? count($roster) : (! empty($v['recipients']) ? count($v['recipients']) : null)),
            'roster_unit' => $grouped ? ($v['roster_unit'] ?? 'in') : null,
            'order_mode' => $v['order_mode'],
            'wearer_name' => $roster !== null ? null : (trim((string) ($v['wearer_name'] ?? '')) ?: null),
            ...$this->optionSnapshot,
            'standard_size' => $this->standardSize,
            'measure_area' => $this->area,
            'size_breakdown_bottom' => $itemized ? null : ($this->sizeBreakdownBottom ?: null),
            'customer_fabric' => $v['material_source'] === 'customer_supplied' ? ($v['material_description'] ?? null) : null,
            // Same key the walk-in form uses for its fabric deduction (the total already has it taken off).
            'own_fabric_deduction' => $this->fabricDeduction > 0 ? number_format($this->fabricDeduction, 2, '.', '') : null,
            // One price for everyone (the walk-in form and the quotation read it), or the lines when people differ.
            'item_rate' => $this->unitPrice !== null ? (string) $this->unitPrice : null,
            'price_lines' => count($this->priceLines) > 1 ? $this->priceLines : null,
            'payment_method_preference' => $v['payment_method'] ?? null,
            'cut' => $roster === null ? ($v['cut'] ?? null) : null,
            'measurement_source' => $roster === null ? ($v['measurement_source'] ?? null) : null,
            'rush_requested' => $this->rush ? 'Yes' : null,
            // A copy of what the service asked when this order was placed: editing the service later never changes it.
            'measurement_config' => $this->profiled() ? $this->measureConfig : null,
            'sleeve_style' => ! empty($v['sleeve_style']) ? MeasurementTemplates::sleeveLabel($v['sleeve_style']) : null,
            // Readable for the job card and the ticket; add_on_items keeps the exact list and prices.
            'add_ons' => $addOns ? implode(', ', array_map(fn ($a) => $a['label'].' (+₱'.number_format($a['amount'], 2).' each)', $addOns)) : null,
            'add_on_items' => $addOns ?: null,
            'add_ons_total' => $addOns ? $this->addOnTotal : null,
            'needed_by' => ! empty($v['needed_by']) ? Carbon::parse($v['needed_by'])->toDateString() : null,
        ], fn ($x) => $x !== null && $x !== '');

        // Which rule was paid under, for the screens that read it (full or the deposit).
        $data['payment_term'] = $this->requirements['payment_policy'] === 'full' ? 'full' : 'downpayment';

        return $data;
    }

    /** The job order's own columns. */
    private function jobOrderFields(string $orderNumber, array $data): array
    {
        $v = $this->v;

        return [
            // A rush order paid under the service's (or design's) own rush rule keeps that rule, so its deposit check
            // agrees with what was paid. Otherwise the order snapshots the usual rule itself (JobOrder::booted).
            ...($this->rush && $this->requirements['rush_payment_policy'] !== null ? [
                'payment_policy' => $this->requirements['payment_policy'],
                'payment_policy_percent' => $this->requirements['payment_policy_percent'],
            ] : []),
            'order_number' => $orderNumber,
            'tracking_code' => TrackingCode::make($this->store),
            'intake_channel' => 'online',
            'store_branch_id' => $this->branch?->id,
            'customer_id' => $this->customerId,
            'service_id' => $this->service->id,
            // One job order for the whole set.
            'service_package_id' => $this->package?->id,
            'measurement_id' => $this->measurementId,
            'quantity' => $this->quantity,
            // No garment_category: this order belongs to a service, and the legacy garment
            // taxonomy is left untouched rather than being forced into the 10 old values.
            'catalog_item_id' => $this->design?->id,
            'material_source' => $v['material_source'],
            // "Have the shop measure me" etc. (one person only); the job page shows the measurement visit for 'shop'.
            'measurement_source' => in_array($v['measurement_source'] ?? null, JobOrder::MEASUREMENT_SOURCES, true) && ! isset($data['team_roster'])
                ? $v['measurement_source'] : null,
            'is_rush' => $this->rush,
            'rush_fee' => $this->rushFee,
            'total_amount' => $this->totalAmount,
            'balance' => $this->totalAmount,
            'payment_status' => 'unpaid',
            'status' => 'pending',
            // Same as the other online order entry points: the order runs the shop's normal
            // confirm -> quote -> approve -> verify deposit -> production pipeline.
            'uses_confirmation_flow' => true,
            'notes' => ! empty($v['notes']) ? 'Customer note: '.$v['notes'] : null,
            // Sheets ride along with the reference photos, same as walk-in.
            'reference_images' => array_values(array_unique([...($v['reference_images'] ?? []), ...$this->sheets()])),
            'reference_link' => $v['reference_link'] ?? null,
            'custom_order_data' => $data ?: null,
        ];
    }

    /**
     * The people / lines and measurement profiles. Numbers the customer typed become profiles marked as theirs; a
     * saved profile they linked is kept as it is, never re-versioned behind their back.
     */
    private function saveLinesAndProfiles(JobOrder $jobOrder): void
    {
        if ($this->stagedImport) {
            RosterImportService::commitToOrder($this->stagedImport, $jobOrder, true);
        } elseif ($this->hasPreparedLines()) {
            JobOrderRosterService::persist($jobOrder, $this->store, $this->service, $this->preparedNormalized, true);
            $jobOrder->refresh();
        } elseif ($this->roster !== null) {
            // Each Custom Fit person's measurements become their own profile on the customer's account.
            JobMeasurementSync::syncRoster($this->store, $jobOrder, 'customer');
        } elseif (! $this->measurementId) {
            JobMeasurementSync::syncForJob($this->store, $jobOrder, 'customer');
        }
    }

    /** The owner gets "New order" (and the receipt to verify); the branch's managers get "New online request". */
    private function notifyShop(JobOrder $jobOrder): void
    {
        $storeOwner = $this->store->owner;
        if ($storeOwner) {
            $storeOwner->notify(new NewJobOrderNotification($jobOrder));
            if ($this->gcash) {
                // The receipt sent with the order waits for the shop's check (Payments → Verify).
                $storeOwner->notify(new PaymentReceivedNotification($jobOrder, $this->amountDue, true));
            }
        }
        ShopActivityNotifier::onlineRequest($this->store, $jobOrder);
    }

    // ---------------------------------------------------------------- Small helpers

    /** The answer the order form reads when the order can't be placed. */
    private function refuse(array $body, int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, ...$body], $status);
    }

    /** An option that says which part it covers (top, bottom or both). */
    private function coversPart(?ServicePricing $option): bool
    {
        return $option && in_array($option->covers, ServicePricing::COVERS, true);
    }

    /** The shop saved this service's measurement setup, and it asks for body measurements. */
    private function profiled(): bool
    {
        return $this->configured && $this->measureConfig['profile'] !== 'none';
    }

    private function hasPreparedLines(): bool
    {
        return $this->preparedNormalized && $this->preparedNormalized['items'] !== [];
    }

    private function sheets(): array
    {
        return $this->v['measurement_sheets'] ?? [];
    }
}
