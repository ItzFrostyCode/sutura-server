<?php

namespace Tests\Feature\Api\V1;

use App\Models\CatalogItem;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServicePackage;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SizingResourceLibraryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::create(['name' => 'store_owner', 'description' => 'Owner']);
        $this->owner = User::factory()->create();
        $this->owner->roles()->attach($role);
        $this->store = $this->makeStore($this->owner, 'Sizing Shop');
    }

    public function test_one_resource_can_be_reused_by_services_packages_and_designs(): void
    {
        $service = Service::create(['store_id' => $this->store->id, 'name' => 'Custom tailoring']);
        $package = ServicePackage::create(['store_id' => $this->store->id, 'name' => 'Formal set']);
        $design = CatalogItem::create([
            'store_id' => $this->store->id,
            'service_id' => $service->id,
            'name' => 'Formal design',
            'price' => 0,
        ]);
        $resource = $this->actingAs($this->owner)
            ->postJson("/api/v1/stores/{$this->store->id}/sizing-resources", [
                'name' => 'Standard size chart',
                'kind' => 'size_chart',
                'images' => [],
                'standard_size_chart' => [
                    'unit' => 'cm',
                    'columns' => [['key' => 'chest', 'label' => 'Chest', 'part' => 'top']],
                    'rows' => [['size' => 'M', 'cut' => 'Unisex', 'values' => ['chest' => 96]]],
                ],
                'size_guide' => [
                    'title' => 'How to measure',
                    'intro' => 'Measure over light clothing.',
                    'steps' => [['key' => 'chest', 'label' => 'Chest', 'area' => 'top', 'instruction' => 'Measure around the fullest part.']],
                ],
            ])->assertCreated()
            ->assertJsonPath('data.name', 'Standard size chart')
            ->json('data');

        $resourceId = $resource['id'];
        $base = "/api/v1/stores/{$this->store->id}/sizing-resource-assignments";
        foreach ([
            ['service', $service->id],
            ['package', $package->id],
            ['design', $design->id],
        ] as [$type, $id]) {
            $this->actingAs($this->owner)->putJson($base, [
                'entity_type' => $type,
                'entity_id' => $id,
                'resource_ids' => [$resourceId],
            ])->assertOk()->assertJsonPath('data.0.id', $resourceId);
        }

        $this->assertSame([$resourceId], $service->fresh()->sizingResources->pluck('id')->all());
        $this->assertSame([$resourceId], $package->fresh()->sizingResources->pluck('id')->all());
        $this->assertSame([$resourceId], $design->fresh()->sizingResources->pluck('id')->all());

        $this->actingAs($this->owner)->getJson("/api/v1/stores/{$this->store->id}/sizing-resources")
            ->assertOk()
            ->assertJsonPath('data.0.services_count', 1)
            ->assertJsonPath('data.0.packages_count', 1)
            ->assertJsonPath('data.0.designs_count', 1);

        $this->getJson("/api/v1/public/stores/{$this->store->slug}/services")
            ->assertOk()
            ->assertJsonPath('data.0.sizing_resources.0.id', $resourceId);
        $this->getJson("/api/v1/public/stores/{$this->store->slug}/service-packages")
            ->assertOk()
            ->assertJsonPath('data.0.sizing_resources.0.id', $resourceId);
        $this->getJson("/api/v1/catalog/{$this->store->slug}/{$design->id}")
            ->assertOk()
            ->assertJsonPath('data.sizing_resources.0.id', $resourceId);
    }

    public function test_assignment_rejects_another_shops_resource_and_deletion_detaches_it(): void
    {
        $otherOwner = User::factory()->create();
        $otherOwner->roles()->attach(Role::firstOrCreate(['name' => 'store_owner'], ['description' => 'Owner']));
        $otherStore = $this->makeStore($otherOwner, 'Other Sizing Shop');
        $otherResource = \App\Models\SizingResource::create([
            'store_id' => $otherStore->id,
            'name' => 'Private chart',
            'kind' => 'size_chart',
            'images' => ['https://example.test/chart.png'],
        ]);
        $service = Service::create(['store_id' => $this->store->id, 'name' => 'Custom tailoring']);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/stores/{$this->store->id}/sizing-resource-assignments", [
                'entity_type' => 'service',
                'entity_id' => $service->id,
                'resource_ids' => [$otherResource->id],
            ])
            ->assertUnprocessable();

        $this->actingAs($otherOwner)
            ->postJson("/api/v1/stores/{$this->store->id}/sizing-resources", [
                'name' => 'Unauthorized',
                'kind' => 'other',
                'images' => ['https://example.test/private.png'],
            ])
            ->assertForbidden();
        $this->actingAs($otherOwner)
            ->getJson("/api/v1/stores/{$this->store->id}/sizing-resources")
            ->assertForbidden();

        $localResource = \App\Models\SizingResource::create([
            'store_id' => $this->store->id,
            'name' => 'Local chart',
            'kind' => 'size_chart',
            'images' => ['https://example.test/local.png'],
        ]);
        $service->sizingResources()->attach($localResource);

        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/stores/{$this->store->id}/sizing-resources/{$localResource->id}")
            ->assertOk();

        $this->assertDatabaseMissing('sizing_resources', ['id' => $localResource->id]);
        $this->assertDatabaseMissing('service_sizing_resource', [
            'service_id' => $service->id,
            'sizing_resource_id' => $localResource->id,
        ]);
    }

    private function makeStore(User $owner, string $name): Store
    {
        return Store::create([
            'owner_id' => $owner->id,
            'name' => $name,
            'slug' => str($name)->slug().'-'.uniqid(),
            'address' => '1 Test St',
            'city' => 'Davao',
            'province' => 'Davao del Sur',
            'status' => 'approved',
        ]);
    }
}
