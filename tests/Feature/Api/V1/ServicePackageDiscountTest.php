<?php

namespace Tests\Feature\Api\V1;

use App\Models\Role;
use App\Models\Service;
use App\Models\ServicePackage;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServicePackageDiscountTest extends TestCase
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
        $this->store = Store::create([
            'owner_id' => $this->owner->id,
            'name' => 'Package Discount Shop',
            'slug' => 'package-discount-'.uniqid(),
            'address' => '1 Test St',
            'city' => 'Davao',
            'province' => 'Davao del Sur',
            'status' => 'approved',
        ]);
    }

    public function test_combo_discount_is_saved_exposed_to_customers_and_removed(): void
    {
        $services = collect([
            Service::create(['store_id' => $this->store->id, 'name' => 'Jacket', 'base_price' => 600]),
            Service::create(['store_id' => $this->store->id, 'name' => 'Trousers', 'base_price' => 400]),
        ]);
        $package = ServicePackage::create([
            'store_id' => $this->store->id,
            'name' => 'Formal set',
            'bundle_price' => null,
            'is_active' => true,
        ]);
        $package->services()->sync($services->pluck('id')->all());
        $start = now('Asia/Manila')->toDateString();
        $end = now('Asia/Manila')->addDays(6)->toDateString();
        $url = "/api/v1/stores/{$this->store->id}/service-packages/{$package->id}/discount";

        $this->actingAs($this->owner)->putJson($url, [
            'percent' => 25,
            'starts_on' => $start,
            'ends_on' => $end,
        ])->assertOk()
            ->assertJsonPath('data.base_price', 1000)
            ->assertJsonPath('data.sale_price', 750);

        $this->assertSame(750.0, $package->fresh('services')->effectiveBundlePrice());
        $this->getJson("/api/v1/public/stores/{$this->store->slug}/service-packages")
            ->assertOk()
            ->assertJsonPath('data.0.sale_percent', 25)
            ->assertJsonPath('data.0.base_price', 1000)
            ->assertJsonPath('data.0.sale_price', 750);

        $this->actingAs($this->owner)->deleteJson($url)
            ->assertOk()
            ->assertJsonPath('data.sale_price', null);

        $this->assertNull($package->fresh()->sale_percent);
        $this->assertSame(1000.0, $package->fresh('services')->effectiveBundlePrice());
    }
}
