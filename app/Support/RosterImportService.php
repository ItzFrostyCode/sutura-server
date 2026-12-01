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

    /** Dynamic CSV/XLSX template schema tailored to the service's measurement config, pricing options & sizes. */
    public static function templateDefinition(Service $service, ?Store $store = null): array
    {
        $store ??= $service->store;
        $standards = StandardSizeCharts::resolve($store, $service);
        $config = MeasurementTemplates::forService($service);
        $unit = $standards['standard_size_chart']['unit'] ?? ($store?->default_measurement_unit ?: 'in');
        $pricings = $service->pricing()->get();

        $topKeysList = MeasurementTemplates::keysFor('top');
        $bottomKeysList = MeasurementTemplates::keysFor('bottom');
        $topKeys = array_values(array_intersect($topKeysList, array_keys($config['fields'] ?? [])));
        $bottomKeys = array_values(array_intersect($bottomKeysList, array_keys($config['fields'] ?? [])));
        $otherKeys = array_values(array_diff(array_keys($config['fields'] ?? []), $topKeys, $bottomKeys));

        if ($config['profile'] !== 'none' && $topKeys === [] && $bottomKeys === [] && $otherKeys === []) {
            $topKeys = ['chest', 'shoulders', 'top_length'];
            $bottomKeys = ['waist', 'hips', 'pants_length'];
        }

        $columns = [
            ['key' => 'name', 'label' => 'Recipient Name', 'required' => true],
            ['key' => 'option', 'label' => 'Garment Selection', 'required' => false, 'options' => $pricings->pluck('label')->values()->all()],
            ['key' => 'quantity', 'label' => 'Quantity', 'required' => true],
            ['key' => 'cut', 'label' => 'Cut', 'required' => true, 'options' => $standards['cuts']],
            ['key' => 'sizing_method', 'label' => 'Sizing Method', 'required' => true, 'options' => ['Standard Size', 'Custom Fit', 'Measure at shop']],
            ['key' => 'size', 'label' => 'Top / Primary Size', 'required' => false, 'options' => $standards['available_sizes']],
        ];

        $hasBottomOption = $pricings->contains(fn ($p) => in_array($p->covers, ['bottom', 'both'], true))
            || in_array($config['profile'] ?? '', ['bottom', 'top_bottom'], true);
        if ($hasBottomOption) {
            $columns[] = ['key' => 'bottom_size', 'label' => 'Bottom Size', 'required' => false, 'options' => $standards['available_sizes']];
        }

        $fieldLabels = self::fieldLabelsMap();

        foreach (array_merge($topKeys, $bottomKeys, $otherKeys) as $mKey) {
            $label = $fieldLabels[$mKey] ?? ucwords(str_replace('_', ' ', $mKey));
            $rule = $config['fields'][$mKey] ?? 'optional';
            $columns[] = [
                'key' => "metric:{$mKey}",
                'metric_key' => $mKey,
                'label' => "{$label} ({$unit})",
                'part' => in_array($mKey, $topKeysList, true) && ! in_array($mKey, $bottomKeysList, true)
                    ? 'top'
                    : (in_array($mKey, $bottomKeysList, true) && ! in_array($mKey, $topKeysList, true) ? 'bottom' : 'other'),
                'required' => $rule === 'required',
            ];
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
            'cuts' => $standards['cuts'],
            'pricing_options' => $pricings->map(fn ($p) => ['id' => $p->id, 'label' => $p->label, 'covers' => $p->covers, 'sold_as' => $p->sold_as, 'amount' => (float) $p->amount])->values()->all(),
            'columns' => $columns,
            'sample_rows' => self::buildSampleRows($columns, $pricings->first(), $hasBottomOption),
        ];
    }

    /** Generates clean CSV template text ready for immediate download. */
    public static function templateCsv(Service $service, ?Store $store = null): string
    {
        $def = self::templateDefinition($service, $store);
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, array_column($def['columns'], 'label'));
        foreach ($def['sample_rows'] as $row) {
            $ordered = [];
            foreach ($def['columns'] as $col) {
                $ordered[] = $row[$col['key']] ?? '';
            }
            fputcsv($handle, $ordered);
        }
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
        $standards = StandardSizeCharts::resolve($store, $service);
        $allowedSizesMap = [];
        foreach ($standards['available_sizes'] as $s) {
            $allowedSizesMap[mb_strtolower(trim($s))] = $s;
        }
        $config = MeasurementTemplates::forService($service);
        $unit = $standards['standard_size_chart']['unit'] ?? ($store->default_measurement_unit ?: 'in');
        $maxVal = MeasurementTemplates::maxFor($unit);
        $pricings = $service->pricing()->get();
        $defaultOption = $defaultPricingId ? $pricings->firstWhere('id', $defaultPricingId) : $pricings->first();
        $hasSeparatePartOptions = $pricings->whereIn('covers', ServicePricing::COVERS)->count() > 1;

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
                $rowErrors[] = ['field' => 'name', 'message' => 'Recipient name is required.'];
            }
            // The cut is required: the shop cuts a different pattern for each. "mens", "Ladies" and the like are read as
            // the shop's own words; anything else is an error, never guessed.
            $knownCut = collect(StandardSizeCharts::CUTS)->first(fn ($c) => self::cutKey($c) === self::cutKey($cut));
            if ($cut === '') {
                $rowErrors[] = ['field' => 'cut', 'message' => 'Cut is required ('.implode(', ', StandardSizeCharts::CUTS).').'];
            } elseif (! $knownCut) {
                $rowErrors[] = ['field' => 'cut', 'message' => "Unknown cut \"{$cut}\" (allowed: ".implode(', ', StandardSizeCharts::CUTS).').'];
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
                    $rowErrors[] = ['field' => 'option', 'message' => "Unknown garment option \"{$optionStr}\"."];
                }
            }

            $part = $row['garment_part'] ?? ($option?->covers ?: match ($config['profile'] ?? 'one_piece') {
                'top' => 'top',
                'bottom' => 'bottom',
                'top_bottom' => 'both',
                default => 'one_piece',
            });
            $soldAs = $option?->sold_as ?: ($part === 'both' ? 'set' : 'garment');
            $garmentsPerUnit = $soldAs === 'set' ? 2 : 1;

            if ($hasSeparatePartOptions && $optionStr === '' && $defaultOption === null) {
                $rowErrors[] = ['field' => 'option', 'message' => 'Choose Top, Bottom, or Set for this recipient.'];
            }

            // Duplicate check: same recipient + same garment part within this upload
            if ($name !== '') {
                $dupKey = mb_strtolower($name).'|'.$part;
                if (isset($seenKeys[$dupKey])) {
                    $rowErrors[] = ['field' => 'name', 'message' => "Duplicate recipient \"{$name}\" for {$part} (first seen on row {$seenKeys[$dupKey]}). Combine into Quantity or give another recipient name."];
                } else {
                    $seenKeys[$dupKey] = $rowNumber;
                }
            }

            // Quantity
            if (! is_numeric($qtyRaw) || (int) $qtyRaw < 1 || (float) $qtyRaw != (int) $qtyRaw) {
                $rowErrors[] = ['field' => 'quantity', 'message' => "Quantity must be a whole number of 1 or more (got \"{$qtyRaw}\")."];
                $qty = 1;
            } else {
                $qty = (int) $qtyRaw;
            }

            // Sizing method resolution
            $hasAnyMetric = count(array_filter($metrics, fn ($v) => trim((string) $v) !== '')) > 0;
            $method = match (true) {
                str_contains($methodRaw, 'custom') || mb_strtolower($sizeRaw) === 'custom fit' => JobOrderItem::SIZING_CUSTOM,
                str_contains($methodRaw, 'shop') || mb_strtolower($sizeRaw) === 'measure at shop' => JobOrderItem::SIZING_SHOP,
                str_contains($methodRaw, 'standard') || $methodRaw === '' && $sizeRaw !== '' => JobOrderItem::SIZING_STANDARD,
                $methodRaw === '' && $hasAnyMetric => JobOrderItem::SIZING_CUSTOM,
                default => JobOrderItem::SIZING_STANDARD,
            };

            $canonicalSize = null;
            $canonicalBottom = null;

            if ($method === JobOrderItem::SIZING_STANDARD) {
                $norm = $allowedSizesMap[mb_strtolower($sizeRaw)] ?? null;
                if (! $norm) {
                    $allowedList = implode(', ', $standards['available_sizes']);
                    $rowErrors[] = ['field' => 'size', 'message' => $sizeRaw === '' ? "Standard size is required (allowed: {$allowedList})." : "Invalid standard size \"{$sizeRaw}\" (allowed: {$allowedList})."];
                } else {
                    $canonicalSize = $norm;
                }

                if ($part === 'both') {
                    $bRaw = $bottomRaw !== '' ? $bottomRaw : $sizeRaw;
                    $bNorm = $allowedSizesMap[mb_strtolower($bRaw)] ?? null;
                    if (! $bNorm) {
                        $rowErrors[] = ['field' => 'bottom_size', 'message' => "Invalid bottom size \"{$bRaw}\"."];
                    } else {
                        $canonicalBottom = $bNorm;
                    }
                }
            } elseif ($method === JobOrderItem::SIZING_CUSTOM) {
                $canonicalSize = JobOrder::CUSTOM_SIZE;
                if ($part === 'both') {
                    $canonicalBottom = JobOrder::CUSTOM_SIZE;
                }

                // Enforce only relevant body measurements for the chosen part!
                $requiredKeys = self::requiredMetricsForPart($config, $part);
                $missing = [];
                foreach ($requiredKeys as $reqKey) {
                    $val = trim((string) ($metrics[$reqKey] ?? ''));
                    if ($val === '') {
                        $missing[] = $reqKey;
                    }
                }
                if ($missing !== []) {
                    $rowErrors[] = ['field' => 'metrics', 'message' => 'Missing required '.strtoupper($part).' measurements: '.implode(', ', $missing).'.'];
                }

                foreach ($metrics as $mk => $mv) {
                    $mvTrim = trim((string) $mv);
                    if ($mvTrim === '') {
                        continue;
                    }
                    if (! is_numeric($mvTrim) || (float) $mvTrim <= 0 || (float) $mvTrim > $maxVal) {
                        $rowErrors[] = ['field' => "metrics.{$mk}", 'message' => "Invalid {$mk} value \"{$mvTrim}\" (must be 0.1–{$maxVal} {$unit})."];
                    }
                }

                if (! $hasAnyMetric && $missing === []) {
                    $rowErrors[] = ['field' => 'metrics', 'message' => 'Custom Fit requires at least one body measurement value.'];
                }
            } else {
                $canonicalSize = JobOrder::SHOP_SIZED;
                if ($part === 'both') {
                    $canonicalBottom = JobOrder::SHOP_SIZED;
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

            $metricsPayload = array_filter($metrics, fn ($v) => trim((string) $v) !== '');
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
                'message' => "This service requires a minimum order quantity of {$minimumQuantity}; {$totalUnits} was detected.",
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
            fputcsv($handle, [
                $err['row'] ?? '',
                $err['recipient_name'] ?? '',
                $err['field'] ?? '',
                $err['message'] ?? '',
            ]);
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
                        fputcsv($handle, [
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
                        ]);
                    }
                });
        } else {
            foreach ((array) ($job->custom_order_data['team_roster'] ?? []) as $i => $r) {
                fputcsv($handle, [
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
                ]);
            }
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return (string) $csv;
    }

    /** "Men's", "mens", "MEN" → "men": how two spellings of a cut are compared. */
    private static function cutKey(string $cut): string
    {
        $k = preg_replace('/[^a-z]/', '', mb_strtolower($cut));

        return match ($k) {
            'men', 'mens', 'male' => 'men',
            'ladies', 'lady', 'women', 'womens', 'female' => 'ladies',
            'kid', 'kids', 'children', 'child' => 'kids',
            default => $k,
        };
    }

    private static function requiredMetricsForPart(array $config, string $part): array
    {
        $topKeys = MeasurementTemplates::keysFor('top');
        $bottomKeys = MeasurementTemplates::keysFor('bottom');
        $fields = (array) ($config['fields'] ?? []);
        $required = [];
        foreach ($fields as $key => $rule) {
            if ($rule !== 'required') {
                continue;
            }
            $isTop = in_array($key, $topKeys, true);
            $isBottom = in_array($key, $bottomKeys, true);
            if ($part === 'top' && ! ($isTop && ! ($key === 'waist' || $key === 'hips'))) {
                continue;
            }
            if ($part === 'bottom' && ! $isBottom) {
                continue;
            }
            $required[] = $key;
        }

        return $required;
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
        $map['sleeve'] = 'metric:sleeve_length';
        $map['sleeve length'] = 'metric:sleeve_length';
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
            $normKey = mb_strtolower(trim((string) $rawKey));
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

    private static function buildSampleRows(array $columns, ?ServicePricing $defaultOption, bool $hasBottom): array
    {
        $optLabel = $defaultOption?->label ?: 'Standard Item';
        $row1 = ['name' => 'Ana Santos', 'option' => $optLabel, 'quantity' => 2, 'cut' => "Ladies'", 'sizing_method' => 'Standard Size', 'size' => 'M', 'bottom_size' => $hasBottom ? 'M' : '', 'notes' => ''];
        $row2 = ['name' => 'Carlo Reyes', 'option' => $optLabel, 'quantity' => 1, 'cut' => "Men's", 'sizing_method' => 'Custom Fit', 'size' => 'Custom Fit', 'bottom_size' => $hasBottom ? 'Custom Fit' : '', 'notes' => ''];
        foreach ($columns as $c) {
            if (str_starts_with($c['key'], 'metric:')) {
                $row2[$c['key']] = match ($c['metric_key'] ?? '') {
                    'chest' => 40,
                    'waist' => 33,
                    'hips' => 40,
                    'shoulders' => 18,
                    'top_length' => 27,
                    'pants_length' => 40,
                    default => 16,
                };
            }
        }

        return [$row1, $row2];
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
