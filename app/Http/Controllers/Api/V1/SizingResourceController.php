<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CatalogItem;
use App\Models\Service;
use App\Models\ServicePackage;
use App\Models\SizingResource;
use App\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;

class SizingResourceController extends Controller
{
    public function index(Request $request, Store $store): JsonResponse
    {
        $user = $request->user();
        $canView = $user && ($user->id === $store->owner_id
            || $store->staff()->where('user_id', $user->id)->exists());
        abort_unless($canView, 403, 'You do not have access to this shop.');

        $resources = SizingResource::query()
            ->where('store_id', $store->id)
            ->withCount(['services', 'packages', 'designs'])
            ->orderBy('name')
            ->get();

        return response()->json(['success' => true, 'data' => $resources]);
    }

    public function store(Request $request, Store $store): JsonResponse
    {
        $this->authorizeStoreManagement($request, $store);
        $resource = SizingResource::create(['store_id' => $store->id, ...$this->validatedResource($request)]);

        return response()->json(['success' => true, 'data' => $resource], 201);
    }

    public function update(Request $request, Store $store, SizingResource $sizingResource): JsonResponse
    {
        $this->authorizeStoreManagement($request, $store);
        if ($sizingResource->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => 'This sizing resource is not part of your shop.'], 404);
        }

        $sizingResource->update($this->validatedResource($request));

        return response()->json(['success' => true, 'data' => $sizingResource->fresh()->loadCount(['services', 'packages', 'designs'])]);
    }

    public function destroy(Request $request, Store $store, SizingResource $sizingResource): JsonResponse
    {
        $this->authorizeStoreManagement($request, $store);
        if ($sizingResource->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => 'This sizing resource is not part of your shop.'], 404);
        }

        $sizingResource->delete();

        return response()->json(['success' => true, 'message' => 'Sizing resource deleted.']);
    }

    public function assign(Request $request, Store $store): JsonResponse
    {
        $this->authorizeStoreManagement($request, $store);
        $validated = $request->validate([
            'entity_type' => ['required', Rule::in(['service', 'package', 'design'])],
            'entity_id' => ['required', 'integer'],
            'resource_ids' => ['present', 'array', 'max:50'],
            'resource_ids.*' => [
                'integer',
                Rule::exists('sizing_resources', 'id')->where('store_id', $store->id),
            ],
        ]);

        $entity = match ($validated['entity_type']) {
            'service' => Service::query()->where('store_id', $store->id)->findOrFail($validated['entity_id']),
            'package' => ServicePackage::query()->where('store_id', $store->id)->findOrFail($validated['entity_id']),
            'design' => CatalogItem::query()->where('store_id', $store->id)->findOrFail($validated['entity_id']),
        };
        $entity->sizingResources()->sync($validated['resource_ids']);

        return response()->json([
            'success' => true,
            'data' => $entity->sizingResources()->orderBy('name')->get(),
        ]);
    }

    private function validatedResource(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', Rule::in(['size_chart', 'measurement_guide', 'other'])],
            'images' => ['nullable', 'array', 'max:10'],
            'images.*' => ['required', 'string', 'max:2048'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'standard_size_chart' => ['nullable', 'array'],
            'standard_size_chart.unit' => ['nullable', Rule::in(['in', 'cm'])],
            'standard_size_chart.columns' => ['nullable', 'array', 'max:20'],
            'standard_size_chart.columns.*.key' => ['nullable', 'string', 'max:64'],
            'standard_size_chart.columns.*.label' => ['nullable', 'string', 'max:40'],
            'standard_size_chart.columns.*.part' => ['nullable', Rule::in(['top', 'bottom', 'both'])],
            'standard_size_chart.rows' => ['nullable', 'array', 'max:40'],
            'standard_size_chart.images' => ['nullable', 'array', 'max:4'],
            'standard_size_chart.images.*' => ['string', 'max:2048'],
            'size_guide' => ['nullable', 'array'],
            'size_guide.title' => ['nullable', 'string', 'max:120'],
            'size_guide.intro' => ['nullable', 'string', 'max:500'],
            'size_guide.fit_tip' => ['nullable', 'string', 'max:500'],
            'size_guide.images' => ['nullable', 'array', 'max:10'],
            'size_guide.images.*' => ['string', 'max:2048'],
            'size_guide.diagram_mode' => ['nullable', Rule::in(['system', 'shop', 'both'])],
            'size_guide.steps' => ['nullable', 'array', 'max:25'],
        ]);

        if (array_key_exists('standard_size_chart', $validated) && is_array($validated['standard_size_chart'])) {
            $validated['standard_size_chart'] = \App\Support\StandardSizeCharts::normalizeChart($validated['standard_size_chart'], 'in', false);
        }
        if (array_key_exists('size_guide', $validated) && is_array($validated['size_guide'])) {
            $validated['size_guide'] = \App\Support\StandardSizeCharts::normalizeGuide($validated['size_guide'], false);
        }

        $hasImages = ! empty($validated['images'])
            || ! empty($validated['standard_size_chart']['images'])
            || ! empty($validated['size_guide']['images']);
        $hasChart = ! empty($validated['standard_size_chart']['rows']);
        $hasGuide = ! empty($validated['size_guide']['title'])
            || ! empty($validated['size_guide']['intro'])
            || ! empty($validated['size_guide']['steps']);
        if (! $hasImages && ! $hasChart && ! $hasGuide) {
            throw ValidationException::withMessages([
                'images' => ['Add an image, size chart, or measurement guide to this resource.'],
            ]);
        }

        $validated['images'] ??= [];

        return $validated;
    }

    private function authorizeStoreManagement(Request $request, Store $store): void
    {
        $user = $request->user();
        $canManage = $user->id === $store->owner_id
            || ($user->hasRole('branch_manager') && $store->staff()
                ->where('user_id', $user->id)
                ->where('is_branch_manager', true)
                ->exists());

        abort_unless($canManage, 403, 'Only the shop owner or a branch manager can manage sizing resources.');
    }
}
