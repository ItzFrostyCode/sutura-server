<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ChecksOrderAccess;
use App\Http\Controllers\Controller;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\JobOrderRecipient;
use App\Models\OrderRosterImport;
use App\Models\Service;
use App\Models\Store;
use App\Support\JobOrderRosterService;
use App\Support\RosterImportService;
use App\Support\SizeSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Paginated recipients/garment items, size-breakdown matrix, duplicate/Same-Size cloning,
 * dynamic Excel/CSV templates, chunked roster imports, row error reports, and CSV exports.
 */
class JobOrderRosterController extends Controller
{
    use ChecksOrderAccess;

    /** Paginated roster + item lines + SQL summary matrix (shop side). */
    public function index(Request $request, Store $store, JobOrder $jobOrder): JsonResponse
    {
        if ($denied = $this->orderAccessDenied($request, $store, $jobOrder)) {
            return $denied;
        }

        return $this->paginatedResponse($request, $jobOrder, JobOrder::mayRevealMoney($request->user()));
    }

    /** Paginated roster + item lines + SQL summary matrix (customer side). */
    public function myOrderRoster(Request $request, JobOrder $jobOrder): JsonResponse
    {
        if ((int) $jobOrder->customer_id !== (int) $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
        }

        return $this->paginatedResponse($request, $jobOrder, true);
    }

    /** Add or update a recipient and their garment lines in a job order (shop owner / branch manager / staff). */
    public function upsertRecipient(Request $request, Store $store, JobOrder $jobOrder): JsonResponse
    {
        if ($denied = $this->orderAccessDenied($request, $store, $jobOrder)) {
            return $denied;
        }

        $v = $request->validate([
            'recipient_id' => 'nullable|integer',
            'name' => 'required|string|max:255',
            'gender' => 'nullable|in:male,female,unisex',
            'cut' => 'nullable|string|max:40',
            'completed' => 'nullable|boolean',
            'extra' => 'nullable|array',
            'items' => 'required|array|min:1|max:25',
            'items.*.pricing_id' => 'nullable|integer',
            'items.*.garment_part' => 'nullable|in:top,bottom,both,one_piece,other',
            'items.*.quantity' => 'nullable|integer|min:1|max:2500',
            'items.*.cut' => 'nullable|string|max:40',
            'items.*.sizing_method' => 'nullable|in:standard,custom,saved,shop',
            'items.*.standard_size' => 'nullable|string|max:50',
            'items.*.standard_size_bottom' => 'nullable|string|max:50',
            'items.*.measurement_id' => 'nullable|integer',
            'items.*.metrics' => 'nullable|array',
            'items.*.notes' => 'nullable|string|max:1000',
        ]);

        $service = $jobOrder->service;
        $prepared = JobOrderRosterService::prepare(
            $service,
            $store,
            $jobOrder->customer_id,
            ['recipients' => [$v]],
            null,
            'store_owner',
            true,
            false,
        );

        if ($prepared['error_message'] !== null) {
            return response()->json(['success' => false, 'message' => $prepared['error_message'], 'errors' => $prepared['errors']], 422);
        }

        $recData = $prepared['recipients'][0];
        $recItems = $prepared['items'];

        $recipient = DB::transaction(function () use ($jobOrder, $store, $service, $v, $recData, $recItems) {
            $existing = ! empty($v['recipient_id'])
                ? JobOrderRecipient::where('job_order_id', $jobOrder->id)->find((int) $v['recipient_id'])
                : null;

            if ($existing) {
                $existing->update([
                    'name' => $recData['name'],
                    'gender' => $recData['gender'],
                    'cut' => $recData['cut'],
                    'extra' => $recData['extra'],
                    'completed' => $recData['completed'],
                ]);
                $existing->items()->delete();
                $target = $existing;
            } else {
                $nextSort = (int) JobOrderRecipient::where('job_order_id', $jobOrder->id)->max('sort_order') + 1;
                $target = JobOrderRecipient::create([
                    'job_order_id' => $jobOrder->id,
                    'store_id' => $store->id,
                    'sort_order' => $nextSort,
                    'name' => $recData['name'],
                    'gender' => $recData['gender'],
                    'cut' => $recData['cut'],
                    'extra' => $recData['extra'],
                    'completed' => $recData['completed'],
                ]);
            }

            foreach ($recItems as $idx => $it) {
                unset($it['recipient_idx']);
                JobOrderItem::create([
                    ...$it,
                    'job_order_id' => $jobOrder->id,
                    'store_id' => $store->id,
                    'recipient_id' => $target->id,
                    'service_id' => $service?->id,
                    'sort_order' => $idx,
                ]);
            }

            return $target;
        });

        $summary = JobOrderRosterService::recomputeOrderSummary($jobOrder);
        $this->dropJsonTeamList($jobOrder);

        return response()->json([
            'success' => true,
            'data' => $recipient->load('items'),
            'summary' => $summary,
        ]);
    }

    /**
     * "Same size" duplication: clones an existing recipient's measurements / sizes onto a NEW person name,
     * optionally adding Bottom garments if previously only Top was configured.
     */
    public function duplicateRecipient(Request $request, Store $store, JobOrder $jobOrder, JobOrderRecipient $recipient): JsonResponse
    {
        if ($denied = $this->orderAccessDenied($request, $store, $jobOrder)) {
            return $denied;
        }
        if ((int) $recipient->job_order_id !== (int) $jobOrder->id) {
            return response()->json(['success' => false, 'message' => 'Recipient does not belong to this order.'], 404);
        }

        $v = $request->validate([
            'name' => 'required|string|max:255',
            'cut' => 'nullable|string|max:40',
            'add_bottom' => 'nullable|boolean',
            'bottom_pricing_id' => 'nullable|integer',
            'bottom_size' => 'nullable|string|max:50',
            'bottom_quantity' => 'nullable|integer|min:1|max:2500',
        ]);

        if (mb_strtolower(trim($v['name'])) === mb_strtolower(trim($recipient->name))) {
            return response()->json(['success' => false, 'message' => 'Use a different wearer name when duplicating size/measurements for another person.'], 422);
        }

        $sourceItems = $recipient->items()->get();
        $cloned = DB::transaction(function () use ($jobOrder, $store, $recipient, $sourceItems, $v) {
            $nextSort = (int) JobOrderRecipient::where('job_order_id', $jobOrder->id)->max('sort_order') + 1;
            $copy = JobOrderRecipient::create([
                'job_order_id' => $jobOrder->id,
                'store_id' => $store->id,
                'sort_order' => $nextSort,
                'name' => trim($v['name']),
                'gender' => $recipient->gender,
                'cut' => $v['cut'] ?? $recipient->cut,
                'extra' => $recipient->extra,
                'completed' => false,
            ]);

            $sort = 0;
            $hasBottom = false;
            foreach ($sourceItems as $src) {
                if (in_array($src->garment_part, [JobOrderItem::PART_BOTTOM, JobOrderItem::PART_BOTH], true)) {
                    $hasBottom = true;
                }
                JobOrderItem::create([
                    'job_order_id' => $jobOrder->id,
                    'store_id' => $store->id,
                    'recipient_id' => $copy->id,
                    'service_id' => $src->service_id,
                    'service_pricing_id' => $src->service_pricing_id,
                    'measurement_id' => $src->measurement_id,
                    'garment_part' => $src->garment_part,
                    'option_label' => $src->option_label,
                    'sold_as' => $src->sold_as,
                    'garments_per_unit' => $src->garments_per_unit,
                    'cut' => $v['cut'] ?? $src->cut,
                    'sizing_method' => $src->sizing_method,
                    'standard_size' => $src->standard_size,
                    'standard_size_bottom' => $src->standard_size_bottom,
                    'quantity' => $src->quantity,
                    'garment_count' => $src->garment_count,
                    'unit_price' => $src->unit_price,
                    'add_on_total' => $src->add_on_total,
                    'line_total' => $src->line_total,
                    'measurement_snapshot' => $src->measurement_snapshot,
                    'sleeve_style' => $src->sleeve_style,
                    'notes' => $src->notes,
                    'sort_order' => $sort++,
                ]);
            }

            if (! empty($v['add_bottom']) && ! $hasBottom) {
                $service = $jobOrder->service;
                $bottomPricing = ! empty($v['bottom_pricing_id'])
                    ? $service?->pricing()->find((int) $v['bottom_pricing_id'])
                    : $service?->pricing()->where('covers', 'bottom')->first();
                $qty = max(1, (int) ($v['bottom_quantity'] ?? 1));
                $unitPrice = $bottomPricing ? (float) $bottomPricing->amount : (float) ($service?->effective_price ?? 0);
                JobOrderItem::create([
                    'job_order_id' => $jobOrder->id,
                    'store_id' => $store->id,
                    'recipient_id' => $copy->id,
                    'service_id' => $service?->id,
                    'service_pricing_id' => $bottomPricing?->id,
                    'garment_part' => JobOrderItem::PART_BOTTOM,
                    'option_label' => $bottomPricing?->label ?? 'Bottom',
                    'sold_as' => 'garment',
                    'garments_per_unit' => 1,
                    'cut' => $v['cut'] ?? $recipient->cut,
                    'sizing_method' => $v['bottom_size'] ? JobOrderItem::SIZING_STANDARD : JobOrderItem::SIZING_SHOP,
                    'standard_size' => $v['bottom_size'] ?? JobOrder::SHOP_SIZED,
                    'quantity' => $qty,
                    'garment_count' => $qty,
                    'unit_price' => $unitPrice,
                    'line_total' => round($unitPrice * $qty, 2),
                    'sort_order' => $sort,
                ]);
            }

            return $copy;
        });

        $summary = JobOrderRosterService::recomputeOrderSummary($jobOrder);
        $this->dropJsonTeamList($jobOrder);

        return response()->json([
            'success' => true,
            'message' => "Copied sizing to {$cloned->name}.",
            'data' => $cloned->load('items'),
            'summary' => $summary,
        ], 201);
    }

    /** Delete a recipient (and their garment lines) cleanly. */
    public function destroyRecipient(Request $request, Store $store, JobOrder $jobOrder, JobOrderRecipient $recipient): JsonResponse
    {
        if ($denied = $this->orderAccessDenied($request, $store, $jobOrder)) {
            return $denied;
        }
        if ((int) $recipient->job_order_id !== (int) $jobOrder->id) {
            return response()->json(['success' => false, 'message' => 'Recipient does not belong to this order.'], 404);
        }

        $recipient->delete();
        $summary = JobOrderRosterService::recomputeOrderSummary($jobOrder);
        $this->dropJsonTeamList($jobOrder);

        return response()->json(['success' => true, 'summary' => $summary]);
    }

    /** Dynamic roster spreadsheet template schema (JSON or downloadable CSV). */
    public function template(Request $request, Service $service): Response
    {
        // pricing_id = the option the customer chose for everyone; the file then only asks for that option's measurements.
        $pricingId = $request->integer('pricing_id') ?: null;
        $def = RosterImportService::templateDefinition($service, $service->store, $pricingId);
        if ($request->query('format') === 'json') {
            return response()->json(['success' => true, 'data' => $def]);
        }

        $csv = RosterImportService::templateCsv($service, $service->store, $pricingId);
        $slug = preg_replace('/[^a-z0-9]+/i', '-', strtolower($service->name));

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="roster-template-'.trim((string) $slug, '-').'.csv"',
        ]);
    }

    /** Validates and stages an uploaded CSV/XLSX file or pre-parsed rows array before creating/updating an order. */
    public function previewImport(Request $request, Store $store): JsonResponse
    {
        $v = $request->validate([
            'service_id' => 'required|integer',
            'pricing_id' => 'nullable|integer',
            'filename' => 'nullable|string|max:255',
            'file' => 'nullable|file|max:10240',
            'rows' => 'nullable|array|max:'.RosterImportService::MAX_IMPORT_ROWS,
            'column_mapping' => 'nullable|array',
            'column_mapping.*' => 'nullable|string|max:100',
        ]);

        $service = Service::where('store_id', $store->id)->find((int) $v['service_id']);
        if (! $service) {
            return response()->json(['success' => false, 'message' => 'Service not found in this shop.'], 404);
        }

        $rawRows = [];
        $filename = $v['filename'] ?? 'roster.csv';
        $format = 'json';

        if ($request->hasFile('file')) {
            $parsed = RosterImportService::parseUploadedFile($request->file('file'));
            $rawRows = $parsed['rows'];
            $format = $parsed['format'];
            $filename = $request->file('file')->getClientOriginalName();
        } elseif (is_array($v['rows'] ?? null)) {
            $rawRows = $v['rows'];
        } else {
            return response()->json(['success' => false, 'message' => 'Upload a CSV/Excel file or send rows to validate.'], 422);
        }

        $import = RosterImportService::stageImport(
            $store,
            $service,
            $request->user(),
            $rawRows,
            $filename,
            $format,
            isset($v['pricing_id']) ? (int) $v['pricing_id'] : null,
            (array) ($v['column_mapping'] ?? []),
        );

        return response()->json([
            'success' => true,
            'data' => [
                'import_id' => $import->id,
                'status' => $import->status,
                'filename' => $import->filename,
                'total_rows' => $import->total_rows,
                'valid_rows' => $import->valid_rows,
                'error_rows' => $import->error_rows,
                'errors' => array_slice((array) ($import->errors_summary ?? []), 0, 100),
                'summary' => $import->summary,
                'preview_rows' => array_slice((array) ($import->staged_rows ?? []), 0, 50),
            ],
        ]);
    }

    /** Status poll for chunked/queued roster imports. */
    public function importStatus(Request $request, Store $store, OrderRosterImport $import): JsonResponse
    {
        if ((int) $import->store_id !== (int) $store->id) {
            return response()->json(['success' => false, 'message' => 'Import batch not found.'], 404);
        }
        $user = $request->user();
        $isOwnerOrStaff = $user->id === $store->owner_id || $store->staff()->where('user_id', $user->id)->exists();
        if (! $isOwnerOrStaff && (int) $import->user_id !== (int) $user->id) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $import->id,
                'job_order_id' => $import->job_order_id,
                'status' => $import->status,
                'total_rows' => $import->total_rows,
                'processed_rows' => $import->processed_rows,
                'valid_rows' => $import->valid_rows,
                'error_rows' => $import->error_rows,
                'errors' => array_slice((array) ($import->errors_summary ?? []), 0, 100),
                'summary' => $import->summary,
                'completed_at' => $import->completed_at,
            ],
        ]);
    }

    /** Downloads row-level error report CSV for an import batch. */
    public function downloadErrors(Request $request, Store $store, OrderRosterImport $import): Response
    {
        if ((int) $import->store_id !== (int) $store->id) {
            return response()->json(['success' => false, 'message' => 'Import batch not found.'], 404);
        }
        $user = $request->user();
        $isOwnerOrStaff = $user->id === $store->owner_id || $store->staff()->where('user_id', $user->id)->exists();
        if (! $isOwnerOrStaff && (int) $import->user_id !== (int) $user->id) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $csv = RosterImportService::errorsCsv($import);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"roster-errors-{$import->id}.csv\"",
        ]);
    }

    /** Commits a staged import onto an existing order (replace or append). */
    public function commitToOrder(Request $request, Store $store, JobOrder $jobOrder): JsonResponse
    {
        if ($denied = $this->orderAccessDenied($request, $store, $jobOrder)) {
            return $denied;
        }
        $v = $request->validate([
            'import_id' => 'required|integer',
            'replace' => 'nullable|boolean',
        ]);
        $import = OrderRosterImport::where('store_id', $store->id)->find((int) $v['import_id']);
        if (! $import || $import->valid_rows === 0) {
            return response()->json(['success' => false, 'message' => 'No valid staged rows available to import.'], 422);
        }

        $updated = RosterImportService::commitToOrder($import, $jobOrder, (bool) ($v['replace'] ?? true));

        return response()->json([
            'success' => true,
            'message' => 'Roster imported successfully.',
            'data' => $updated,
            'summary' => $jobOrder->fresh()->roster_summary,
        ]);
    }

    /** Exports full order recipients + measurements + size breakdown as downloadable CSV (streaming/chunked). */
    public function exportCsv(Request $request, Store $store, JobOrder $jobOrder): Response
    {
        if ($denied = $this->orderAccessDenied($request, $store, $jobOrder)) {
            return $denied;
        }

        $csv = RosterImportService::exportOrderRosterCsv($jobOrder);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"roster-{$jobOrder->order_number}.csv\"",
        ]);
    }

    public function myOrderExportCsv(Request $request, JobOrder $jobOrder): Response
    {
        if ((int) $jobOrder->customer_id !== (int) $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
        }

        $csv = RosterImportService::exportOrderRosterCsv($jobOrder);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"roster-{$jobOrder->order_number}.csv\"",
        ]);
    }

    /**
     * The Sizes page (owner, branch manager, staff): how many of each size the shop's orders in one status group need,
     * counted from the order lines only. category = accepted (default) | not_started | in_production | finishing |
     * pending | on_hold | fitting | adjustment | pickup. Repairs, deleted, completed, cancelled and rejected orders are
     * never counted. Orders saved without lines are listed apart, never guessed. With component/kind (and cut/size) it
     * also lists the orders behind one number, so the shop can open each person's measurements. No money is returned.
     */
    public function storeSizes(Request $request, Store $store): JsonResponse
    {
        $category = (string) $request->query('category', 'accepted');
        $statuses = SizeSummary::statusesFor($category);
        if ($statuses === []) {
            return response()->json(['success' => false, 'message' => 'Choose one of the status groups.'], 422);
        }
        $user = $request->user();
        $branchId = $request->filled('branch_id') ? (int) $request->query('branch_id') : null;
        $serviceId = $request->filled('service_id') ? (int) $request->query('service_id') : null;
        $base = fn () => JobOrder::query()
            ->where('store_id', $store->id)
            ->where(fn ($q) => $q->whereNull('garment_category')->orWhere('garment_category', '<>', 'repair'))
            ->visibleToShopUser($user, $branchId)
            ->when($serviceId, fn ($q) => $q->where('service_id', $serviceId));

        $inGroup = $base()->whereIn('status', $statuses);
        $itemizedIds = (clone $inGroup)->where('uses_normalized_items', true)->select('id');
        $sizes = SizeSummary::forOrders($itemizedIds, $store);

        $notItemized = (clone $inGroup)->where(fn ($q) => $q->where('uses_normalized_items', false)->orWhereNull('uses_normalized_items'));
        $notItemizedCount = (clone $notItemized)->count();
        $notItemizedOrders = $notItemized->with('customer:id,name')->latest('id')->limit(20)
            ->get(['id', 'order_number', 'status', 'quantity', 'customer_id', 'service_id'])
            ->map(fn ($o) => ['id' => $o->id, 'order_number' => $o->order_number, 'status' => $o->status, 'quantity' => (int) $o->quantity, 'customer' => $o->customer?->name])
            ->values();

        // Each status group's own card: orders and physical pieces, never added into another group's total.
        $allStatuses = array_merge(...array_values(SizeSummary::CATEGORIES));
        $orderCounts = $base()->whereIn('status', $allStatuses)->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
        $pieceCounts = DB::table('job_order_items as i')
            ->join('job_orders as o', 'o.id', '=', 'i.job_order_id')
            ->whereIn('i.job_order_id', $base()->whereIn('status', $allStatuses)->where('uses_normalized_items', true)->select('id'))
            ->selectRaw('o.status as status, SUM('.SizeSummary::piecesSql('i').') as pieces')
            ->groupBy('o.status')
            ->pluck('pieces', 'status');
        $cards = [];
        foreach (SizeSummary::CATEGORIES as $key => $list) {
            $cards[] = [
                'key' => $key,
                'statuses' => $list,
                'accepted' => in_array($key, SizeSummary::ACCEPTED, true),
                'orders' => (int) collect($list)->sum(fn ($s) => (int) ($orderCounts[$s] ?? 0)),
                'pieces' => (int) collect($list)->sum(fn ($s) => (int) ($pieceCounts[$s] ?? 0)),
            ];
        }

        // The orders behind one number (e.g. Top · Men's · measured): open each to see the people and measurements.
        $behind = null;
        $component = trim((string) $request->query('component', ''));
        $kind = trim((string) $request->query('kind', ''));
        if ($component !== '' || $kind !== '') {
            $cut = $request->has('cut') ? (string) $request->query('cut') : null;
            $size = $request->filled('size') ? (string) $request->query('size') : null;
            $items = JobOrderItem::query()->whereIn('job_order_id', (clone $itemizedIds));
            SizeSummary::filterItems($items, $component ?: null, $kind ?: null, $cut, $size);
            $perOrder = $items->selectRaw('job_order_id, SUM(quantity) as pieces')->groupBy('job_order_id')->limit(200)->pluck('pieces', 'job_order_id');
            $behind = JobOrder::whereIn('id', $perOrder->keys())->with('customer:id,name')
                ->get(['id', 'order_number', 'status', 'customer_id'])
                ->map(fn ($o) => ['id' => $o->id, 'order_number' => $o->order_number, 'status' => $o->status, 'customer' => $o->customer?->name, 'pieces' => (int) ($perOrder[$o->id] ?? 0)])
                ->sortByDesc('pieces')->values();
        }

        return response()->json([
            'success' => true,
            'data' => [
                'category' => $category,
                'statuses' => $statuses,
                'sizes' => $sizes,
                'cards' => $cards,
                'not_itemized' => ['count' => $notItemizedCount, 'orders' => $notItemizedOrders],
                'orders_behind' => $behind,
            ],
        ]);
    }

    /**
     * After the people are edited here, the order's lines are the only up-to-date list: an older JSON copy of the team
     * list (kept for screens that edit through it) is removed so nothing reads a stale one.
     */
    private function dropJsonTeamList(JobOrder $jobOrder): void
    {
        $data = (array) ($jobOrder->fresh()?->custom_order_data ?? []);
        if (! empty($data['team_roster']) || ! empty($data['size_breakdown_bottom'])) {
            $jobOrder->forceFill(['custom_order_data' => array_merge($data, ['team_roster' => null, 'size_breakdown_bottom' => null])])->saveQuietly();
        }
    }

    private function paginatedResponse(Request $request, JobOrder $jobOrder, bool $revealMoney): JsonResponse
    {
        $perPage = min(100, max(5, (int) $request->query('per_page', 25)));
        $search = trim((string) $request->query('search', ''));
        $size = trim((string) $request->query('size', ''));
        $cut = trim((string) $request->query('cut', ''));
        $part = trim((string) $request->query('part', ''));
        $sizingMethod = trim((string) $request->query('sizing_method', ''));
        // The size summary's own filters (one piece of a set at a time): component = top | bottom | one_piece | other,
        // kind = standard | measured | typed | saved | shop | missing, cut "none" = no cut given.
        $component = trim((string) $request->query('component', ''));
        $kind = trim((string) $request->query('kind', ''));

        // Fast fallback for legacy un-normalized jobs
        if (! $jobOrder->uses_normalized_items) {
            $roster = array_values((array) ($jobOrder->custom_order_data['team_roster'] ?? []));
            $filtered = collect($roster)->filter(function ($r) use ($search, $size, $cut, $part) {
                if (! is_array($r)) {
                    return false;
                }
                if ($search !== '' && ! str_contains(mb_strtolower((string) ($r['name'] ?? $r['player_name'] ?? '')), mb_strtolower($search))) {
                    return false;
                }
                if ($size !== '' && strcasecmp((string) ($r['size'] ?? ''), $size) !== 0 && strcasecmp((string) ($r['bottom_size'] ?? ''), $size) !== 0) {
                    return false;
                }
                if ($cut !== '' && strcasecmp((string) ($r['cut'] ?? ''), $cut) !== 0) {
                    return false;
                }
                if ($part !== '' && ($r['measure_area'] ?? '') !== $part) {
                    return false;
                }

                return true;
            })->values();

            $page = max(1, (int) $request->query('page', 1));
            $total = $filtered->count();
            $slice = $filtered->slice(($page - 1) * $perPage, $perPage)->values()->map(fn ($r, $i) => [
                'id' => (($page - 1) * $perPage) + $i + 1,
                'name' => $r['name'] ?? $r['player_name'] ?? 'Person '.((($page - 1) * $perPage) + $i + 1),
                'gender' => $r['gender'] ?? null,
                'cut' => $r['cut'] ?? null,
                'completed' => (bool) ($r['completed'] ?? false),
                'extra' => $r,
                'items' => [[
                    'id' => (($page - 1) * $perPage) + $i + 1,
                    'garment_part' => $r['measure_area'] ?? 'one_piece',
                    'option_label' => $r['option'] ?? null,
                    'sold_as' => $r['sold_as'] ?? 'garment',
                    'quantity' => (int) ($r['qty'] ?? 1),
                    'garment_count' => ((int) ($r['qty'] ?? 1)) * (($r['sold_as'] ?? 'garment') === 'set' ? 2 : 1),
                    'cut' => $r['cut'] ?? null,
                    'sizing_method' => ($r['size'] ?? '') === JobOrder::CUSTOM_SIZE ? 'custom' : 'standard',
                    'standard_size' => $r['size'] ?? null,
                    'standard_size_bottom' => $r['bottom_size'] ?? null,
                    'measurement_id' => $r['measurement_id'] ?? null,
                    'measurement_snapshot' => ! empty($r['fit']) ? ['summary' => $r['fit']] : null,
                ]],
            ])->all();

            return response()->json([
                'success' => true,
                'data' => $slice,
                'meta' => [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'last_page' => max(1, (int) ceil($total / $perPage)),
                ],
                'summary' => [
                    'recipients_count' => count($roster),
                    'ordered_quantity' => $jobOrder->orderedQuantity(),
                    'garment_count' => $jobOrder->garmentCount(),
                    'size_breakdown' => $jobOrder->custom_order_data['size_breakdown'] ?? [],
                ],
            ]);
        }

        // Normalized SQL paginated path (handles 1,500+ rows smoothly!)
        $recipientsQuery = JobOrderRecipient::where('job_order_id', $jobOrder->id)
            ->with(['items' => function ($q) use ($revealMoney) {
                if (! $revealMoney) {
                    $q->select(['id', 'job_order_id', 'recipient_id', 'service_id', 'service_pricing_id', 'measurement_id', 'garment_part', 'option_label', 'sold_as', 'garments_per_unit', 'cut', 'sizing_method', 'standard_size', 'standard_size_bottom', 'quantity', 'garment_count', 'measurement_snapshot', 'sleeve_style', 'notes', 'completed_qty', 'sort_order']);
                }
            }]);

        if ($search !== '') {
            $needle = '%'.mb_strtolower($search).'%';
            $recipientsQuery->whereRaw('LOWER(name) LIKE ?', [$needle]);
        }
        $pieceFilter = $component !== '' || $kind !== '';
        if ($pieceFilter) {
            $recipientsQuery->whereHas('items', fn ($iq) => SizeSummary::filterItems(
                $iq,
                $component !== '' ? $component : null,
                $kind !== '' ? $kind : null,
                $cut !== '' ? $cut : null,
                $size !== '' ? $size : null,
            ));
        }
        if ($pieceFilter) {
            // Cut and size were applied to the same piece above.
        } elseif ($cut !== '') {
            $recipientsQuery->where(function ($q) use ($cut) {
                $q->where('cut', $cut)->orWhereHas('items', fn ($iq) => $iq->where('cut', $cut));
            });
        }
        $plainSize = $pieceFilter ? '' : $size;
        if ($plainSize !== '' || $part !== '' || $sizingMethod !== '') {
            $recipientsQuery->whereHas('items', function ($iq) use ($plainSize, $part, $sizingMethod) {
                $size = $plainSize;
                if ($size !== '') {
                    $iq->where(fn ($s) => $s->where('standard_size', $size)->orWhere('standard_size_bottom', $size));
                }
                if ($part !== '') {
                    $iq->where('garment_part', $part);
                }
                if ($sizingMethod !== '') {
                    $iq->where('sizing_method', $sizingMethod);
                }
            });
        }

        $paginator = $recipientsQuery->paginate($perPage);

        // Include standalone items (for multi-garment individual orders with 0 recipient rows)
        $standaloneItems = [];
        if ($paginator->total() === 0) {
            $q = JobOrderItem::where('job_order_id', $jobOrder->id)->whereNull('recipient_id');
            if (! $revealMoney) {
                $q->select(['id', 'job_order_id', 'recipient_id', 'service_id', 'service_pricing_id', 'measurement_id', 'garment_part', 'option_label', 'sold_as', 'garments_per_unit', 'cut', 'sizing_method', 'standard_size', 'standard_size_bottom', 'quantity', 'garment_count', 'measurement_snapshot', 'sleeve_style', 'notes', 'completed_qty', 'sort_order']);
            }
            if ($pieceFilter) {
                SizeSummary::filterItems($q, $component ?: null, $kind ?: null, $cut ?: null, $size ?: null);
            }
            $standaloneItems = $q->orderBy('sort_order')->orderBy('id')->limit(500)->get();
        }

        return response()->json([
            'success' => true,
            'data' => $paginator->items(),
            'standalone_items' => $standaloneItems,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            // Summaries saved before the per-part size counts existed are worked out again from the order's lines.
            'summary' => (($jobOrder->roster_summary['version'] ?? 0) >= SizeSummary::VERSION)
                ? $jobOrder->roster_summary
                : JobOrderRosterService::recomputeOrderSummary($jobOrder),
        ]);
    }
}
