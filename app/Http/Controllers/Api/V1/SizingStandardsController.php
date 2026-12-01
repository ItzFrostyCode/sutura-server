<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Models\Store;
use App\Support\StandardSizeCharts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SizingStandardsController extends Controller
{
    /** Public read: Shop's Standard Size Chart + visual Size Guide (optionally merged with ?service_id=). */
    public function publicShow(Store $store, Request $request): JsonResponse
    {
        if (! $store->isPubliclyVisible()) {
            $viewer = auth('sanctum')->user();
            if (! $viewer || $viewer->id !== $store->owner_id) {
                return response()->json(['success' => false, 'message' => 'Store not found.'], 404);
            }
        }

        $service = $request->filled('service_id')
            ? Service::where('store_id', $store->id)->find((int) $request->input('service_id'))
            : null;

        return response()->json([
            'success' => true,
            'data' => StandardSizeCharts::resolve($store, $service),
        ]);
    }

    /** Public service-scoped read: resolves Size Chart & Size Guide for a specific published service. */
    public function publicServiceShow(Service $service): JsonResponse
    {
        $store = $service->store;
        if (! $store) {
            return response()->json(['success' => false, 'message' => 'Service not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => StandardSizeCharts::resolve($store, $service),
        ]);
    }

    /** Shop Dashboard read: current chart, guide, and system defaults. */
    public function show(Store $store, Request $request): JsonResponse
    {
        $service = $request->filled('service_id')
            ? Service::where('store_id', $store->id)->find((int) $request->input('service_id'))
            : null;

        return response()->json([
            'success' => true,
            'data' => [
                ...StandardSizeCharts::resolve($store, $service),
                'defaults' => [
                    'standard_size_chart' => StandardSizeCharts::defaultChart($store->default_measurement_unit ?: 'in'),
                    'size_guide' => StandardSizeCharts::defaultGuide(),
                ],
            ],
        ]);
    }

    /** Shop Owner / Branch Manager saves customized Standard Size Chart and/or visual Size Guide. */
    public function update(Request $request, Store $store): JsonResponse
    {
        $user = $request->user();
        $canManage = $user->id === $store->owner_id
            || ($user->hasRole('branch_manager') && $store->staff()->where('user_id', $user->id)->where('is_branch_manager', true)->exists());

        if (! $canManage) {
            return response()->json(['success' => false, 'message' => 'Only the shop owner or a branch manager can update sizing standards.'], 403);
        }

        $validated = $request->validate([
            'standard_size_chart' => 'nullable|array',
            'standard_size_chart.unit' => 'nullable|in:in,cm',
            'standard_size_chart.columns' => 'nullable|array|max:20',
            'standard_size_chart.rows' => 'nullable|array|max:40',
            // Every key a column or row has must be listed here: validated() drops the ones without a rule.
            'standard_size_chart.columns.*.key' => 'nullable|string|max:64',
            'standard_size_chart.columns.*.label' => 'nullable|string|max:40',
            'standard_size_chart.columns.*.part' => 'nullable|in:top,bottom,both',
            'standard_size_chart.images' => 'nullable|array|max:4',
            'standard_size_chart.images.*' => 'string|max:2048',
            'size_guide' => 'nullable|array',
            'size_guide.title' => 'nullable|string|max:120',
            'size_guide.intro' => 'nullable|string|max:500',
            'size_guide.fit_tip' => 'nullable|string|max:500',
            'size_guide.images' => 'nullable|array|max:10',
            'size_guide.images.*' => 'string|max:2048',
            'size_guide.diagram_mode' => 'nullable|in:system,shop,both',
            'size_guide.steps' => 'nullable|array|max:25',
            'reset_chart' => 'nullable|boolean',
            'reset_guide' => 'nullable|boolean',
        ]);

        $updates = [];
        if (! empty($validated['reset_chart'])) {
            $updates['standard_size_chart'] = null;
        } elseif (array_key_exists('standard_size_chart', $validated) && is_array($validated['standard_size_chart'])) {
            $normalizedChart = StandardSizeCharts::normalizeChart($validated['standard_size_chart'], $store->default_measurement_unit ?: 'in', false);
            if ($normalizedChart['rows'] === []) {
                return response()->json(['success' => false, 'message' => 'Add at least one size row (e.g. XS, S, M, L, XL, XXL).'], 422);
            }
            $updates['standard_size_chart'] = $normalizedChart;
        }

        if (! empty($validated['reset_guide'])) {
            $updates['size_guide'] = null;
        } elseif (array_key_exists('size_guide', $validated) && is_array($validated['size_guide'])) {
            $updates['size_guide'] = StandardSizeCharts::normalizeGuide($validated['size_guide'], false);
        }

        if ($updates !== []) {
            $store->update($updates);
        }

        return response()->json([
            'success' => true,
            'message' => 'Sizing standards updated.',
            'data' => [
                ...StandardSizeCharts::resolve($store->fresh()),
                'defaults' => [
                    'standard_size_chart' => StandardSizeCharts::defaultChart($store->default_measurement_unit ?: 'in'),
                    'size_guide' => StandardSizeCharts::defaultGuide(),
                ],
            ],
        ]);
    }
}
