<?php

namespace App\Support;

use App\Jobs\ProcessRosterImportJob;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\OrderRosterImport;
use App\Models\Service;
use App\Models\ServicePricing;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\UploadedFile;

/**
 * Dynamic Excel (.xlsx) / CSV template generation, row-level validation with duplicate & conditional
 * garment-part checks, downloadable error report generation, and chunked import staging.
 */
final class RosterImportService
{
    public const MAX_IMPORT_ROWS = 2500;

    /** How each sizing way is written in the file. Older words ("Standard Size", "Custom Fit") still read fine. */
    public const METHOD_STANDARD = 'Standard size';

    public const METHOD_MEASURE = 'Measurements';

    public const METHOD_SHOP = 'Measure at shop';

    /**
     * The template for one service (2026-12-02). Its columns follow what is being ordered: a barong (a top) only asks for
     * top measurements, pants only for bottom ones, a set for both. Only the measurements the shop marked required are
     * columns (the optional ones when the shop marked none required), so a 1,000-row file stays narrow. When the customer
     * already chose the option for everyone ($pricingId), there is no "Garment" column and only that option's parts show.
     */
    public static function templateDefinition(Service $service, ?Store $store = null, ?int $pricingId = null): array
    {
        $store ??= $service->store;
        $service->loadMissing('pricing');
        $standards = StandardSizeCharts::resolve($store, $service);
        $config = MeasurementTemplates::forService($service);
        $unit = $standards['standard_size_chart']['unit'] ?? ($store?->default_measurement_unit ?: 'in');
        $pricings = $service->pricing;
        $chosen = $pricingId ? $pricings->firstWhere('id', $pricingId) : null;
        $ways = self::sizingWays($config, $standards['available_sizes']);

        $parts = $chosen
            ? [self::partOf($chosen, $config)]
            : ($pricings->isNotEmpty()
                ? $pricings->map(fn ($p) => self::partOf($p, $config))->unique()->values()->all()
                : [self::partOf(null, $config)]);
        $hasBoth = in_array('both', $parts, true) || (in_array('top', $parts, true) && in_array('bottom', $parts, true));

        $columns = [['key' => 'name', 'label' => 'Recipient Name', 'required' => true]];

        if (! $chosen && $pricings->count() > 1) {
            $columns[] = ['key' => 'option', 'label' => 'Garment Selection', 'required' => true, 'options' => $pricings->pluck('label')->values()->all()];
        }

        $columns[] = ['key' => 'quantity', 'label' => 'Quantity', 'required' => false];
        $columns[] = ['key' => 'cut', 'label' => 'Cut', 'required' => true, 'options' => $standards['cuts']];

        $methodOptions = array_values(array_filter([
            $ways['standard'] ? self::METHOD_STANDARD : null,
            $ways['measure'] ? self::METHOD_MEASURE : null,
            self::METHOD_SHOP,
        ]));
        $columns[] = ['key' => 'sizing_method', 'label' => 'Sizing Method', 'required' => false, 'options' => $methodOptions];

        if ($ways['standard']) {
            $columns[] = ['key' => 'size', 'label' => $hasBoth ? 'Top Size' : 'Size', 'required' => false, 'options' => $standards['available_sizes']];
            if ($hasBoth) {
                $columns[] = ['key' => 'bottom_size', 'label' => 'Bottom Size', 'required' => false, 'options' => $standards['available_sizes']];
            }
        }

        if ($ways['measure']) {
            $fieldLabels = self::fieldLabelsMap();
            $metricParts = [];
            foreach ($parts as $part) {
                foreach (self::columnKeysForPart($config, $part) as $mKey) {
                    $metricParts[$mKey][] = $part;
                }
            }
            // Each key once even when two parts use it: the top's columns first, then the bottom's, each in library order.
            $metricColumns = [];
            foreach (MeasurementTemplates::keysFor('top_bottom') as $mKey) {
                if (! isset($metricParts[$mKey])) {
                    continue;
                }
                $label = $fieldLabels[$mKey] ?? ucwords(str_replace('_', ' ', $mKey));
                $metricColumns[] = [
                    'key' => "metric:{$mKey}",
                    'metric_key' => $mKey,
                    'label' => "{$label} ({$unit})",
                    'part' => self::columnPart($config, $mKey, array_unique($metricParts[$mKey])),
                    'required' => ($config['fields'][$mKey] ?? null) === 'required',
                ];
            }
            $partRank = ['top' => 0, 'other' => 1, 'bottom' => 2];
            foreach ([0, 1, 2] as $rank) {
                foreach ($metricColumns as $col) {
                    if (($partRank[$col['part']] ?? 1) === $rank) {
                        $columns[] = $col;
                    }
                }
            }
        }

        foreach ((array) ($service->roster_fields ?? []) as $rf) {
            if (! is_array($rf) || empty($rf['id'])) {
                continue;
            }
            $columns[] = [
                'key' => "extra:{$rf['id']}",
                'label' => (string) ($rf['label'] ?? $rf['id']),
                'required' => (bool) ($rf['required'] ?? false),
            ];
        }

        $columns[] = ['key' => 'notes', 'label' => 'Notes', 'required' => false];

        return [
            'unit' => $unit,
            'minimum_order_quantity' => max(0, (int) ($service->min_order_qty ?? 0)),
            'available_sizes' => $standards['available_sizes'],
            // A cut's own sizes (the import checks each row against its cut's list).
            'sizes_by_cut' => $standards['sizes_by_cut'] ?? [],
            'cuts' => $standards['cuts'],
            'pricing_options' => $pricings->map(fn ($p) => ['id' => $p->id, 'label' => $p->label, 'covers' => $p->covers, 'sold_as' => $p->sold_as, 'amount' => (float) $p->amount])->values()->all(),
            'chosen_option' => $chosen?->label,
            'parts' => $parts,
            'max_rows' => self::MAX_IMPORT_ROWS,
            'max_value' => MeasurementTemplates::maxFor($unit),
            'columns' => $columns,
            'sample_rows' => self::buildSampleRows($columns, $chosen ?? $pricings->first(), $standards['available_sizes']),
        ];
    }

    /** Generates clean CSV template text ready for immediate download. */
    public static function templateCsv(Service $service, ?Store $store = null, ?int $pricingId = null): string
    {
        // Headers only: example rows left in a CSV would be ordered as real people. The Excel file shows them on its
        // own help sheet instead.
        $def = self::templateDefinition($service, $store, $pricingId);
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, array_column($def['columns'], 'label'));
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return (string) $csv;
    }

    /** Parses an uploaded CSV or XLSX file into associative header=>value rows (without Laravel Excel). */
    public static function parseUploadedFile(UploadedFile $file): array
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: 'csv');
        if ($ext === 'xlsx') {
            return ['format' => 'xlsx', 'rows' => self::parseXlsx($file->getRealPath())];
        }

        return ['format' => 'csv', 'rows' => self::parseCsv($file->getRealPath())];
    }

    /** Validates every row against service rules, standard sizes, duplicates, and conditional custom measurements. */
    public static function stageImport(
        Store $store,
        Service $service,
        User $user,
        array $rawRows,
        string $filename = 'roster.csv',
        string $format = 'csv',
        ?int $defaultPricingId = null,
        array $columnMapping = [],
    ): OrderRosterImport {
        $rows = array_slice($rawRows, 0, self::MAX_IMPORT_ROWS);
        $service->loadMissing('pricing');
        $standards = StandardSizeCharts::resolve($store, $service);
        $config = MeasurementTemplates::forService($service);
        $ways = self::sizingWays($config, $standards['available_sizes']);
        $sizeList = implode(', ', $standards['available_sizes']);
        $fieldLabels = self::fieldLabelsMap();
        $unit = $standards['standard_size_chart']['unit'] ?? ($store->default_measurement_unit ?: 'in');
        $maxVal = MeasurementTemplates::maxFor($unit);
        $pricings = $service->pricing;
        $chosenOption = $defaultPricingId ? $pricings->firstWhere('id', $defaultPricingId) : null;
        // With two or more options and none chosen for everyone, each row has to say what that person gets.
        $optionPerRow = ! $chosenOption && $pricings->count() > 1;
        $defaultOption = $chosenOption ?? ($optionPerRow ? null : $pricings->first());

        $fieldMap = self::buildColumnAliasMap($service);
        foreach ($columnMapping as $source => $target) {
            $fieldMap[mb_strtolower(trim((string) $source))] = (string) $target;
        }
        $validRows = [];
        $errors = [];
        $seenKeys = [];
        $sizeCounts = [];
        $cutCounts = [];
        $methodCounts = ['standard' => 0, 'custom' => 0, 'shop' => 0];
        $totalUnits = 0;
        $totalGarments = 0;

        foreach ($rows as $idx => $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $rowNumber = $idx + 2; // Header is row 1.
            $row = self::mapRawRow($raw, $fieldMap);

            $name = trim((string) ($row['name'] ?? ''));
            $optionStr = trim((string) ($row['option'] ?? ''));
            $qtyRaw = $row['quantity'] ?? '1';
            $cut = trim((string) ($row['cut'] ?? ''));
            $methodRaw = mb_strtolower(trim((string) ($row['sizing_method'] ?? '')));
            $sizeRaw = trim((string) ($row['size'] ?? ''));
            $bottomRaw = trim((string) ($row['bottom_size'] ?? ''));
            $metrics = (array) ($row['metrics'] ?? []);

            $rowErrors = [];
            if ($name === '') {
                $rowErrors[] = ['field' => 'name', 'message' => 'Type the name of the person who will wear it.'];
            }
            // The cut is required: the shop cuts a different pattern for each. "mens", "Ladies" and the like are read as
            // the shop's own words; anything else is an error, never guessed.
            $knownCut = StandardSizeCharts::canonicalCut($cut);
            if ($cut === '') {
                $rowErrors[] = ['field' => 'cut', 'message' => 'Cut is missing. Use '.implode(', ', StandardSizeCharts::CUTS).'.'];
            } elseif (! $knownCut) {
                $rowErrors[] = ['field' => 'cut', 'message' => "Cut \"{$cut}\" is not one we know. Use ".implode(', ', StandardSizeCharts::CUTS).'.'];
            } else {
                $cut = $knownCut;
            }

            // Pricing option & garment component mapping
            $option = $defaultOption;
            if ($optionStr !== '') {
                $matched = self::matchOption($optionStr, $pricings);
                if ($matched) {
                    $option = $matched;
                } elseif (in_array(mb_strtolower($optionStr), ['top', 'top only', 'top_only'], true)) {
                    $option = $pricings->firstWhere('covers', 'top') ?? $defaultOption;
                    $row['garment_part'] = 'top';
                } elseif (in_array(mb_strtolower($optionStr), ['bottom', 'bottom only', 'bottom_only', 'pants', 'skirt'], true)) {
                    $option = $pricings->firstWhere('covers', 'bottom') ?? $defaultOption;
                    $row['garment_part'] = 'bottom';
                } elseif (in_array(mb_strtolower($optionStr), ['both', 'set', 'full set', 'top & bottom', 'top + bottom'], true)) {
                    $option = $pricings->firstWhere('covers', 'both') ?? $defaultOption;
                    $row['garment_part'] = 'both';
                } else {
                    $rowErrors[] = ['field' => 'option', 'message' => "\"{$optionStr}\" is not one of this service's options (".$pricings->pluck('label')->implode(', ').').'];
                }
            } elseif ($optionPerRow) {
                $rowErrors[] = ['field' => 'option', 'message' => 'Say what this person gets ('.$pricings->pluck('label')->implode(', ').').'];
            }

            $part = $row['garment_part'] ?? self::partOf($option, $config);
            $soldAs = $option?->sold_as ?: ($part === 'both' ? 'set' : 'garment');
            $garmentsPerUnit = $soldAs === 'set' ? 2 : 1;
            $partWord = self::partWord($part);

            // The same person twice for the same part is almost always a copy-paste slip.
            if ($name !== '') {
                $dupKey = mb_strtolower($name).'|'.$part;
                if (isset($seenKeys[$dupKey])) {
                    $rowErrors[] = ['field' => 'name', 'message' => "{$name} is already on row {$seenKeys[$dupKey]} for the {$partWord}. Add to the quantity there, or use a different name."];
                } else {
                    $seenKeys[$dupKey] = $rowNumber;
                }
            }

            // A blank quantity means one.
            $qtyText = trim((string) $qtyRaw);
            if ($qtyText === '') {
                $qty = 1;
            } elseif (! is_numeric($qtyText) || (int) $qtyText < 1 || (float) $qtyText != (int) $qtyText) {
                $rowErrors[] = ['field' => 'quantity', 'message' => "Quantity must be a whole number, 1 or more (got \"{$qtyText}\")."];
                $qty = 1;
            } else {
                $qty = (int) $qtyText;
            }

            // The shop's own columns (Section, Department…) it marked as required.
            foreach ((array) ($service->roster_fields ?? []) as $rf) {
                if (is_array($rf) && ! empty($rf['id']) && ! empty($rf['required']) && trim((string) ($row['extra'][$rf['id']] ?? '')) === '') {
                    $rowErrors[] = ['field' => "extra.{$rf['id']}", 'message' => ($rf['label'] ?? $rf['id']).' is required.'];
                }
            }

            // Only the measurements of what this person gets are kept: pants numbers typed on a barong row are dropped.
            $partKeys = self::keptKeysForPart($config, $part);
            $metrics = array_filter(
                array_intersect_key($metrics, array_flip($partKeys)),
                fn ($v) => trim((string) $v) !== '',
            );
            $hasAnyMetric = $metrics !== [];

            // How each piece is sized (2026-12-02). A set's top and bottom are sized on their own (a chart top and a
            // measured bottom is fine), and one piece's size never stands in for the other's. A size column that says
            // "M", "Custom Fit" or "Measure at shop" decides; a blank one follows the Sizing Method column, else what
            // was filled in.
            $rowMethod = match (true) {
                $methodRaw === '' => null,
                str_contains($methodRaw, 'shop') => JobOrderItem::SIZING_SHOP,
                str_contains($methodRaw, 'custom') || str_contains($methodRaw, 'measure') => JobOrderItem::SIZING_CUSTOM,
                str_contains($methodRaw, 'standard') => JobOrderItem::SIZING_STANDARD,
                default => 'unknown',
            };
            if ($rowMethod === 'unknown') {
                $rowErrors[] = ['field' => 'sizing_method', 'message' => "Sizing method \"{$methodRaw}\" is not one we know. Use ".implode(', ', array_filter([$ways['standard'] ? self::METHOD_STANDARD : null, $ways['measure'] ? self::METHOD_MEASURE : null, self::METHOD_SHOP])).'.'];
            }
            $cutSizes = $ways['standard'] ? StandardSizeCharts::sizesForCut($standards['standard_size_chart'], $cut) : [];
            $cutSizeList = $cutSizes === [] ? 'none for this cut' : implode(', ', $cutSizes);
            $pieces = $part === 'both' ? ['top' => [$sizeRaw, 'size'], 'bottom' => [$bottomRaw, 'bottom_size']] : [$part => [$sizeRaw, 'size']];

            $labels = [];
            $kinds = [];
            foreach ($pieces as $piece => [$label, $column]) {
                $low = mb_strtolower($label);
                $kind = match (true) {
                    $low === 'custom fit' => JobOrderItem::SIZING_CUSTOM,
                    in_array($low, ['measure at shop', 'to be measured'], true) => JobOrderItem::SIZING_SHOP,
                    $label !== '' => JobOrderItem::SIZING_STANDARD,
                    $rowMethod !== null && $rowMethod !== 'unknown' => $rowMethod,
                    $hasAnyMetric => JobOrderItem::SIZING_CUSTOM,
                    default => $ways['standard'] ? JobOrderItem::SIZING_STANDARD : ($ways['measure'] ? JobOrderItem::SIZING_CUSTOM : JobOrderItem::SIZING_SHOP),
                };
                $pieceWord = $part === 'both' ? $piece : $partWord;
                $kinds[$piece] = $kind;

                if ($kind === JobOrderItem::SIZING_STANDARD) {
                    if (! $ways['standard']) {
                        $rowErrors[] = ['field' => $column, 'message' => "This service has no size chart, so the {$pieceWord} can't take a size. Type the measurements, or choose Measure at shop."];
                    } else {
                        $match = collect($cutSizes)->first(fn ($s) => strcasecmp($s, $label) === 0);
                        if ($match === null) {
                            $sizeName = $part === 'both' ? ucfirst($piece).' size' : 'Size';
                            $rowErrors[] = ['field' => $column, 'message' => $label === ''
                                ? "{$sizeName} is missing. Pick one from the shop's chart for {$cut} ({$cutSizeList})."
                                : "{$sizeName} \"{$label}\" is not on the shop's chart for {$cut} ({$cutSizeList})."];
                        } else {
                            $labels[$piece] = $match;
                        }
                    }
                } elseif ($kind === JobOrderItem::SIZING_CUSTOM) {
                    if (! $ways['measure']) {
                        $rowErrors[] = ['field' => $column, 'message' => $ways['standard']
                            ? "This service takes sizes from the shop's chart only ({$sizeList})."
                            : 'The shop takes the measurements for this service. Choose Measure at shop.'];
                    }
                    $labels[$piece] = JobOrder::CUSTOM_SIZE;
                } else {
                    $labels[$piece] = JobOrder::SHOP_SIZED;
                }
            }

            // The required measurements of each measured piece only (a chart top with a measured bottom is only asked
            // for the bottom's).
            $measuredPieces = array_keys(array_filter($kinds, fn ($k) => $k === JobOrderItem::SIZING_CUSTOM));
            if ($measuredPieces !== [] && $ways['measure']) {
                $requiredPart = count($measuredPieces) > 1 ? 'both' : $measuredPieces[0];
                $measuredWord = $part === 'both' && count($measuredPieces) === 1 ? $measuredPieces[0] : $partWord;
                $missing = [];
                foreach (self::requiredMetricsForPart($config, $requiredPart) as $reqKey) {
                    if (! isset($metrics[$reqKey])) {
                        $missing[] = $fieldLabels[$reqKey] ?? $reqKey;
                    }
                }
                if ($missing !== []) {
                    $rowErrors[] = ['field' => 'metrics', 'message' => "Missing measurements for the {$measuredWord}: ".implode(', ', $missing).'.'];
                } elseif (! $hasAnyMetric) {
                    $rowErrors[] = ['field' => 'metrics', 'message' => "Type at least one measurement for the {$measuredWord}."];
                }
            }

            // The line's own sizing way: measured when any piece is, the shop's when every piece is, else the chart.
            $method = in_array(JobOrderItem::SIZING_CUSTOM, $kinds, true) ? JobOrderItem::SIZING_CUSTOM
                : (array_unique(array_values($kinds)) === [JobOrderItem::SIZING_SHOP] ? JobOrderItem::SIZING_SHOP : JobOrderItem::SIZING_STANDARD);
            $canonicalSize = $part === 'both' ? ($labels['top'] ?? null) : ($labels[$part] ?? null);
            $canonicalBottom = $part === 'both' ? ($labels['bottom'] ?? null) : null;

            // Any measurement that was typed must be a real number, whatever the sizing way.
            foreach ($metrics as $mk => $mv) {
                $mvTrim = trim((string) $mv);
                if (! is_numeric($mvTrim) || (float) $mvTrim <= 0 || (float) $mvTrim > $maxVal) {
                    $label = $fieldLabels[$mk] ?? $mk;
                    $rowErrors[] = ['field' => "metrics.{$mk}", 'message' => "{$label} \"{$mvTrim}\" is not a measurement. Type a number from 0.1 to {$maxVal} ({$unit})."];
                } else {
                    $metrics[$mk] = (string) (0 + $mvTrim);
                }
            }

            if ($rowErrors !== []) {
                foreach ($rowErrors as $re) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'recipient_name' => $name ?: '(blank)',
                        'field' => $re['field'],
                        'message' => $re['message'],
                    ];
                }
                continue;
            }

            $metricsPayload = $metrics;
            if ($metricsPayload !== []) {
                $metricsPayload['unit'] = $unit;
            }

            $validRows[] = [
                'name' => $name,
                'cut' => $cut !== '' ? $cut : 'Unisex',
                'extra' => (array) ($row['extra'] ?? []),
                'items' => [[
                    'pricing_id' => $option?->id,
                    'garment_part' => $part,
                    'option_label' => $option?->label,
                    'sold_as' => $soldAs,
                    'quantity' => $qty,
                    'cut' => $cut !== '' ? $cut : 'Unisex',
                    'sizing_method' => $method,
                    'standard_size' => $canonicalSize,
                    'standard_size_bottom' => $canonicalBottom,
                    'metrics' => $metricsPayload ?: null,
                    'notes' => trim((string) ($row['notes'] ?? '')) ?: null,
                ]],
            ];

            $totalUnits += $qty;
            $totalGarments += $qty * $garmentsPerUnit;
            $methodCounts[$method] = ($methodCounts[$method] ?? 0) + ($qty * $garmentsPerUnit);
            $sizeKey = $canonicalSize ?: 'Custom Fit';
            $sizeCounts[$sizeKey] = ($sizeCounts[$sizeKey] ?? 0) + $qty;
            $cutKey = $cut !== '' ? $cut : 'Unisex';
            $cutCounts[$cutKey] = ($cutCounts[$cutKey] ?? 0) + ($qty * $garmentsPerUnit);
        }

        $minimumQuantity = (int) ($service->min_order_qty ?? 0);
        if ($minimumQuantity > 0 && $totalUnits < $minimumQuantity) {
            $errors[] = [
                'row' => 0,
                'recipient_name' => 'Import',
                'field' => 'quantity',
                'message' => 'This service needs at least '.number_format($minimumQuantity).'. The list has '.number_format($totalUnits).'.',
            ];
        }

        $errorRowNums = count(array_unique(array_column($errors, 'row')));

        return OrderRosterImport::create([
            'store_id' => $store->id,
            'user_id' => $user->id,
            'service_id' => $service->id,
            'filename' => mb_substr($filename, 0, 255),
            'file_format' => in_array($format, ['xlsx', 'csv', 'json'], true) ? $format : 'csv',
            'status' => $errorRowNums > 0 && $validRows === [] ? OrderRosterImport::STATUS_FAILED : OrderRosterImport::STATUS_PENDING,
            'total_rows' => count($rows),
            'processed_rows' => count($rows),
            'valid_rows' => count($validRows),
            'error_rows' => $errorRowNums,
            'staged_rows' => $validRows,
            'errors_summary' => array_slice($errors, 0, 500),
            'summary' => [
                'ordered_quantity' => $totalUnits,
                'garment_count' => $totalGarments,
                'size_breakdown' => $sizeCounts,
                'cut_breakdown' => $cutCounts,
                'method_breakdown' => $methodCounts,
                // Per part, cut and size, chart sizes apart from measured ones (the same shape the order page shows).
                'sizes' => SizeSummary::fromLines(
                    array_merge(...array_map(fn ($r) => $r['items'], $validRows ?: [['items' => []]])),
                    $service,
                    $store,
                    count($validRows),
                ),
            ],
        ]);
    }

    /** Commits a staged import onto a JobOrder in chunks (sync or queued cleanly). */
    public static function commitToOrder(OrderRosterImport $import, JobOrder $job, bool $replaceExisting = true): OrderRosterImport
    {
        ProcessRosterImportJob::dispatchSyncIfSupported($import->id, $job->id, $replaceExisting);

        return $import->fresh();
    }

    /** Builds a CSV string of all validation errors on an import batch. */
    public static function errorsCsv(OrderRosterImport $import): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['Row', 'Recipient Name', 'Field', 'Error']);
        foreach ((array) ($import->errors_summary ?? []) as $err) {
            fputcsv($handle, self::csvSafe([
                $err['row'] ?? '',
                $err['recipient_name'] ?? '',
                $err['field'] ?? '',
                $err['message'] ?? '',
            ]));
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return (string) $csv;
    }

    /** Streams a full roster export CSV across 1,500+ rows without high memory consumption. */
    public static function exportOrderRosterCsv(JobOrder $job): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, [
            'Recipient #', 'Recipient Name', 'Cut', 'Garment Option', 'Part', 'Quantity',
            'Physical Garments', 'Sizing Method', 'Primary Size', 'Bottom Size',
            'Measurement Profile', 'Body Measurements', 'Unit Price', 'Line Total', 'Notes',
        ]);

        if ($job->uses_normalized_items) {
            $index = 0;
            $job->orderItems()
                ->with(['recipient:id,sort_order,name,cut'])
                ->orderBy('recipient_id')
                ->orderBy('sort_order')
                ->chunk(250, function ($items) use ($handle, &$index) {
                    foreach ($items as $item) {
                        $index++;
                        $snap = (array) ($item->measurement_snapshot ?? []);
                        $metricsList = [];
                        foreach ((array) ($snap['metrics'] ?? []) as $k => $v) {
                            if (! in_array($k, ['unit', 'garment'], true) && $v !== null && $v !== '') {
                                $metricsList[] = "{$k}: {$v}";
                            }
                        }
                        fputcsv($handle, self::csvSafe([
                            $item->recipient ? ((int) $item->recipient->sort_order + 1) : $index,
                            $item->recipient?->name ?? 'Customer',
                            $item->cut ?: ($item->recipient?->cut ?: 'Unisex'),
                            $item->option_label ?: ucfirst($item->garment_part),
                            $item->garment_part,
                            $item->quantity,
                            $item->garment_count,
                            $item->sizing_method,
                            $item->standard_size ?: '',
                            $item->standard_size_bottom ?: '',
                            $snap['profile_name'] ?? '',
                            implode('; ', $metricsList),
                            number_format((float) $item->unit_price, 2, '.', ''),
                            number_format((float) $item->line_total, 2, '.', ''),
                            $item->notes ?? '',
                        ]));
                    }
                });
        } else {
            foreach ((array) ($job->custom_order_data['team_roster'] ?? []) as $i => $r) {
                fputcsv($handle, self::csvSafe([
                    $i + 1,
                    $r['name'] ?? $r['player_name'] ?? 'Person '.($i + 1),
                    $r['cut'] ?? 'Unisex',
                    $r['option'] ?? 'Order Item',
                    $r['measure_area'] ?? 'one_piece',
                    $r['qty'] ?? 1,
                    $r['qty'] ?? 1,
                    ($r['size'] ?? '') === JobOrder::CUSTOM_SIZE ? 'custom' : 'standard',
                    $r['size'] ?? '',
                    $r['bottom_size'] ?? '',
                    '',
                    $r['fit'] ?? '',
                    '',
                    '',
                    $r['remarks'] ?? '',
                ]));
            }
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return (string) $csv;
    }

    /**
     * A row for a CSV the shop opens in Excel. Text a customer typed that starts with =, +, -, @ or a tab could run as a
     * formula there, so it gets a leading apostrophe and shows as plain text.
     */
    private static function csvSafe(array $cells): array
    {
        return array_map(
            fn ($v) => is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$v : $v,
            $cells,
        );
    }

    /** Which sizing ways a file may use: a size from the shop's chart, typed measurements, or neither (sized at the shop). */
    private static function sizingWays(array $config, array $sizes): array
    {
        $sizing = (array) ($config['sizing'] ?? ['custom']);

        return [
            'standard' => in_array('standard', $sizing, true) && $sizes !== [],
            'measure' => ($config['profile'] ?? 'none') !== 'none' && in_array('custom', $sizing, true) && ! empty($config['fields']),
        ];
    }

    /** The part of the outfit one option makes: what the option says it covers, else what the service measures. */
    private static function partOf(?ServicePricing $option, array $config): string
    {
        if ($option && in_array($option->covers, ServicePricing::COVERS, true)) {
            return $option->covers;
        }

        return match ($config['profile'] ?? 'none') {
            'top' => 'top',
            'bottom' => 'bottom',
            'top_bottom' => 'both',
            default => 'one_piece',
        };
    }

    /** "the top", "the bottom", "the top and bottom", "the garment" in messages. */
    private static function partWord(string $part): string
    {
        return match ($part) {
            'top' => 'top',
            'bottom' => 'bottom',
            'both' => 'top and bottom',
            default => 'garment',
        };
    }

    /**
     * The shop's measurements (required and optional) that belong to one part. On a service that makes both a top and a
     * bottom, waist and hips belong to the bottom, so a top-only person is never asked for them.
     */
    private static function keptKeysForPart(array $config, string $part): array
    {
        $fields = array_keys((array) ($config['fields'] ?? []));
        $profile = $config['profile'] ?? 'none';

        return array_values(match (true) {
            $part === 'bottom' => array_intersect($fields, MeasurementTemplates::keysFor('bottom')),
            $part === 'top' && $profile === 'top_bottom' => array_diff(array_intersect($fields, MeasurementTemplates::keysFor('top')), ['waist', 'hips']),
            $part === 'top' && $profile === 'bottom' => array_intersect($fields, MeasurementTemplates::keysFor('top')),
            default => $fields,
        });
    }

    /** The required measurements of one part. */
    private static function requiredMetricsForPart(array $config, string $part): array
    {
        return array_values(array_filter(
            self::keptKeysForPart($config, $part),
            fn ($key) => ($config['fields'][$key] ?? null) === 'required',
        ));
    }

    /** The template's measurement columns for one part: the required ones, or the optional ones when none is required. */
    private static function columnKeysForPart(array $config, string $part): array
    {
        return self::requiredMetricsForPart($config, $part) ?: self::keptKeysForPart($config, $part);
    }

    /** Which part a measurement column is for (top, bottom, or other = the whole garment), for the file's notes. */
    private static function columnPart(array $config, string $key, array $parts): string
    {
        return match ($config['profile'] ?? 'none') {
            'top' => 'top',
            'bottom' => 'bottom',
            'top_bottom' => in_array($key, self::keptKeysForPart($config, 'top'), true) ? 'top' : 'bottom',
            default => count($parts) === 1 && in_array($parts[0], ['top', 'bottom'], true) ? $parts[0] : 'other',
        };
    }

    private static function fieldLabelsMap(): array
    {
        $labels = [];
        foreach (MeasurementTemplates::keysFor('top_bottom') as $k) {
            $labels[$k] = match ($k) {
                'shoulders' => 'Shoulder Width',
                'sleeve' => 'Sleeve Length',
                default => ucwords(str_replace('_', ' ', $k)),
            };
        }

        return $labels;
    }

    private static function buildColumnAliasMap(Service $service): array
    {
        $map = [
            'recipient name' => 'name',
            'name' => 'name',
            'player name' => 'name',
            'wearer' => 'name',
            'garment selection' => 'option',
            'garment option' => 'option',
            'option' => 'option',
            'garment' => 'option',
            'quantity' => 'quantity',
            'qty' => 'quantity',
            'cut' => 'cut',
            'sizing method' => 'sizing_method',
            'sizing' => 'sizing_method',
            'fit method' => 'sizing_method',
            'top / primary size' => 'size',
            'primary size' => 'size',
            'what they get' => 'option',
            'gets' => 'option',
            'top size' => 'size',
            'size' => 'size',
            'bottom size' => 'bottom_size',
            'notes' => 'notes',
            'remarks' => 'notes',
        ];

        foreach (self::fieldLabelsMap() as $k => $lblText) {
            $lbl = mb_strtolower($lblText);
            $map[$k] = "metric:{$k}";
            $map[$lbl] = "metric:{$k}";
            $map["{$lbl} (in)"] = "metric:{$k}";
            $map["{$lbl} (cm)"] = "metric:{$k}";
        }
        $map['chest'] = 'metric:chest';
        $map['waist'] = 'metric:waist';
        $map['hips'] = 'metric:hips';
        $map['shoulders'] = 'metric:shoulders';
        $map['shoulder width'] = 'metric:shoulders';
        $map['sleeve'] = 'metric:sleeve';
        $map['sleeve length'] = 'metric:sleeve';
        $map['top length'] = 'metric:top_length';
        $map['shirt length'] = 'metric:top_length';
        $map['pants length'] = 'metric:pants_length';
        $map['inseam'] = 'metric:inseam';

        foreach ((array) ($service->roster_fields ?? []) as $rf) {
            if (! is_array($rf) || empty($rf['id'])) {
                continue;
            }
            $map[mb_strtolower((string) $rf['id'])] = "extra:{$rf['id']}";
            if (! empty($rf['label'])) {
                $map[mb_strtolower((string) $rf['label'])] = "extra:{$rf['id']}";
            }
        }

        return $map;
    }

    private static function mapRawRow(array $raw, array $fieldMap): array
    {
        $mapped = ['metrics' => (array) ($raw['metrics'] ?? []), 'extra' => (array) ($raw['extra'] ?? [])];
        foreach ($raw as $rawKey => $val) {
            if (is_array($val)) {
                continue;
            }
            // "Chest (in) *" and "chest" are the same column: case, a required star and the unit are ignored.
            $normKey = trim(rtrim(mb_strtolower(trim((string) $rawKey)), '* '));
            $cleanKey = preg_replace('/\s*\((in|cm)\)\s*$/i', '', $normKey);
            $target = $fieldMap[$normKey] ?? $fieldMap[$cleanKey] ?? $rawKey;

            if (str_starts_with((string) $target, 'metric:')) {
                $mKey = substr((string) $target, 7);
                if (! isset($mapped['metrics'][$mKey]) && trim((string) $val) !== '') {
                    $mapped['metrics'][$mKey] = trim((string) $val);
                }
            } elseif (str_starts_with((string) $target, 'extra:')) {
                $eKey = substr((string) $target, 6);
                if (trim((string) $val) !== '') {
                    $mapped['extra'][$eKey] = trim((string) $val);
                }
            } else {
                $mapped[$target] = $val;
            }
        }

        return $mapped;
    }

    private static function matchOption(string $label, $pricings): ?ServicePricing
    {
        $needle = mb_strtolower(trim($label));
        foreach ($pricings as $p) {
            if (mb_strtolower(trim((string) $p->label)) === $needle) {
                return $p;
            }
        }

        return null;
    }

    /**
     * Two example rows that pass the import as they are: one sized from the chart (when the shop has one) and one with
     * measurements (when the service takes them). Only the file's own columns are filled.
     */
    private static function buildSampleRows(array $columns, ?ServicePricing $option, array $sizes): array
    {
        $keys = array_column($columns, 'key');
        $methods = [];
        foreach ($columns as $c) {
            if ($c['key'] === 'sizing_method') {
                $methods = $c['options'] ?? [];
            }
        }
        $canStandard = in_array('size', $keys, true);
        $canMeasure = in_array(self::METHOD_MEASURE, $methods, true);
        $size = $sizes[intdiv(count($sizes), 2)] ?? 'M';
        $unitIsCm = collect($columns)->contains(fn ($c) => str_ends_with((string) $c['label'], '(cm)'));

        $base = fn (string $name, string $cut) => array_filter([
            'name' => $name,
            'option' => in_array('option', $keys, true) ? ($option?->label ?? '') : null,
            'quantity' => 1,
            'cut' => $cut,
        ], fn ($v) => $v !== null);

        $chartRow = $base('Ana Santos', "Ladies'") + array_filter([
            'sizing_method' => self::METHOD_STANDARD,
            'size' => $size,
            'bottom_size' => in_array('bottom_size', $keys, true) ? $size : null,
        ], fn ($v) => $v !== null);

        $measureRow = $base('Carlo Reyes', "Men's") + ['sizing_method' => self::METHOD_MEASURE];
        foreach ($columns as $c) {
            if (! str_starts_with($c['key'], 'metric:')) {
                continue;
            }
            $inches = match ($c['metric_key'] ?? '') {
                'chest' => 40, 'waist' => 32, 'hips' => 38, 'shoulders' => 17, 'top_length' => 28, 'sleeve' => 24,
                'neck' => 15, 'inseam' => 30, 'pants_length' => 40, 'thigh' => 22, 'leg_opening' => 8, default => 16,
            };
            $measureRow[$c['key']] = $unitIsCm ? round($inches * 2.54) : $inches;
        }

        return array_values(array_filter([
            $canStandard ? $chartRow : null,
            $canMeasure ? $measureRow : null,
        ])) ?: [$base('Ana Santos', "Ladies'") + ['sizing_method' => self::METHOD_SHOP]];
    }

    private static function parseCsv(string $path): array
    {
        $rows = [];
        if (! ($handle = fopen($path, 'r'))) {
            return [];
        }
        $headers = fgetcsv($handle);
        if (! is_array($headers)) {
            fclose($handle);

            return [];
        }
        // Strip UTF-8 BOM from first header cell if present.
        if (isset($headers[0])) {
            $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
        }
        $headers = array_map(fn ($h) => trim((string) $h), $headers);

        while (($line = fgetcsv($handle)) !== false) {
            if (count(array_filter($line, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $assoc = [];
            foreach ($headers as $i => $h) {
                if ($h !== '') {
                    $assoc[$h] = $line[$i] ?? '';
                }
            }
            $rows[] = $assoc;
            if (count($rows) >= self::MAX_IMPORT_ROWS) {
                break;
            }
        }
        fclose($handle);

        return $rows;
    }

    /** Zero-dependency XLSX worksheet reader using ZipArchive + SimpleXML. */
    private static function parseXlsx(string $path): array
    {
        if (! class_exists(\ZipArchive::class)) {
            return [];
        }
        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            return [];
        }

        $sharedStrings = [];
        $ssXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($ssXml !== false) {
            $sx = @simplexml_load_string($ssXml);
            if ($sx !== false) {
                foreach ($sx->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string) $si->t;
                    } else {
                        $parts = [];
                        foreach ($si->r as $r) {
                            $parts[] = (string) $r->t;
                        }
                        $sharedStrings[] = implode('', $parts);
                    }
                }
            }
        }

        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        if ($sheetXml === false) {
            return [];
        }

        $sheet = @simplexml_load_string($sheetXml);
        if ($sheet === false || ! isset($sheet->sheetData->row)) {
            return [];
        }

        $rawMatrix = [];
        foreach ($sheet->sheetData->row as $row) {
            $cells = [];
            foreach ($row->c as $c) {
                $ref = (string) ($c['r'] ?? '');
                $colLetters = preg_replace('/\d+/', '', $ref);
                $colIdx = $colLetters !== '' ? self::colLettersToIndex($colLetters) : count($cells);
                $type = (string) ($c['t'] ?? '');
                $val = '';
                if ($type === 's') {
                    $val = $sharedStrings[(int) ($c->v ?? 0)] ?? '';
                } elseif ($type === 'inlineStr') {
                    $val = (string) ($c->is->t ?? '');
                } else {
                    $val = (string) ($c->v ?? '');
                }
                $cells[$colIdx] = $val;
            }
            if ($cells !== []) {
                ksort($cells);
                $rawMatrix[] = $cells;
            }
            if (count($rawMatrix) > self::MAX_IMPORT_ROWS + 1) {
                break;
            }
        }

        if (count($rawMatrix) < 2) {
            return [];
        }

        $headerCells = array_shift($rawMatrix);
        $rows = [];
        foreach ($rawMatrix as $cells) {
            if (count(array_filter($cells, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $assoc = [];
            foreach ($headerCells as $colIdx => $h) {
                $hTrim = trim((string) $h);
                if ($hTrim !== '') {
                    $assoc[$hTrim] = $cells[$colIdx] ?? '';
                }
            }
            $rows[] = $assoc;
        }

        return $rows;
    }

    private static function colLettersToIndex(string $letters): int
    {
        $letters = strtoupper($letters);
        $index = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $index = ($index * 26) + (ord($letters[$i]) - 64);
        }

        return max(0, $index - 1);
    }
}
