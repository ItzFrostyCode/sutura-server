<?php

namespace Tests\Feature\Api\V1;

use App\Models\CatalogItem;
use App\Models\Role;
use App\Models\Store;
use App\Models\StorePost;
use App\Models\StoreSubscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanGateTest extends TestCase
{
    use RefreshDatabase;

    private function storeWithPlan(string $slug): array
    {
        $role = Role::firstOrCreate(['name' => 'store_owner'], ['description' => 'Store Owner']);
        $user = User::factory()->create();
        $user->roles()->attach($role);

        $store = Store::create([
            'owner_id' => $user->id,
            'name' => 'Shop '.ucfirst($slug),
            'slug' => 'shop-'.$slug.'-'.uniqid(),
            'address' => '123 St',
            'city' => 'Davao',
            'province' => 'Davao del Sur',
            'status' => 'approved',
        ]);

        $plan = SubscriptionPlan::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'price_monthly' => $slug === 'basic' ? 299 : ($slug === 'pro' ? 799 : 1999),
            'max_staff' => $slug === 'basic' ? 2 : ($slug === 'pro' ? 5 : -1),
            'max_services' => $slug === 'basic' ? 10 : ($slug === 'pro' ? 50 : -1),
            'max_branches' => $slug === 'premium' ? -1 : 0,
            'is_active' => true,
        ]);

        StoreSubscription::create([
            'store_id' => $store->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
        ]);

        return [$user, $store];
    }

    public function test_basic_plan_is_refused_from_pro_and_premium_endpoints(): void
    {
        [$user, $store] = $this->storeWithPlan('basic');

        $catalogItem = CatalogItem::create([
            'store_id' => $store->id,
            'name' => 'Legacy Design',
            'price' => 1500,
        ]);

        $post = StorePost::create([
            'store_id' => $store->id,
            'image_urls' => ['https://example.com/a.jpg'],
            'caption' => 'Old post',
        ]);

        // Catalog create & update are Pro (delete remains open).
        $this->actingAs($user)
            ->postJson("/api/v1/stores/{$store->id}/catalog", ['name' => 'New Design', 'price' => 1200])
            ->assertStatus(403)
            ->assertJsonPath('code', 'plan_required')
            ->assertJsonPath('required_plan', 'pro');

        $this->actingAs($user)
            ->putJson("/api/v1/stores/{$store->id}/catalog/{$catalogItem->id}", ['name' => 'Edited'])
            ->assertStatus(403)
            ->assertJsonPath('required_plan', 'pro');

        $this->actingAs($user)
            ->deleteJson("/api/v1/stores/{$store->id}/catalog/{$catalogItem->id}")
            ->assertStatus(200);

        // Portfolio posts create & update are Pro (delete remains open).
        $this->actingAs($user)
            ->postJson("/api/v1/stores/{$store->id}/posts", [
                'image_urls' => ['https://example.com/a.jpg'],
                'caption' => 'New showcase',
            ])
            ->assertStatus(403)
            ->assertJsonPath('required_plan', 'pro');

        $this->actingAs($user)
            ->putJson("/api/v1/stores/{$store->id}/posts/{$post->id}", ['caption' => 'Edited'])
            ->assertStatus(403)
            ->assertJsonPath('required_plan', 'pro');

        $this->actingAs($user)
            ->deleteJson("/api/v1/stores/{$store->id}/posts/{$post->id}")
            ->assertStatus(200);

        // SMS auto/review is Pro (turning off remains open).
        $this->actingAs($user)
            ->putJson("/api/v1/stores/{$store->id}/sms/settings", ['sms_mode' => 'auto'])
            ->assertStatus(403)
            ->assertJsonPath('required_plan', 'pro');

        $this->actingAs($user)
            ->putJson("/api/v1/stores/{$store->id}/sms/settings", ['sms_mode' => 'off'])
            ->assertStatus(200);

        // Staff productivity (Pro), Branch comparison (Premium), Receipt export (Premium).
        $this->actingAs($user)
            ->getJson("/api/v1/stores/{$store->id}/analytics/staff")
            ->assertStatus(403)
            ->assertJsonPath('required_plan', 'pro');

        $this->actingAs($user)
            ->getJson("/api/v1/stores/{$store->id}/analytics/branches")
            ->assertStatus(403)
            ->assertJsonPath('required_plan', 'premium');

        $this->actingAs($user)
            ->getJson("/api/v1/stores/{$store->id}/receipts/export?format=csv")
            ->assertStatus(403)
            ->assertJsonPath('required_plan', 'premium');
    }

    public function test_pro_plan_unlocks_pro_features_but_stays_gated_from_premium(): void
    {
        [$user, $store] = $this->storeWithPlan('pro');

        $this->actingAs($user)
            ->postJson("/api/v1/stores/{$store->id}/posts", [
                'image_urls' => ['https://example.com/a.jpg'],
                'caption' => 'Completed barong',
            ])
            ->assertStatus(201);

        $this->actingAs($user)
            ->putJson("/api/v1/stores/{$store->id}/sms/settings", ['sms_mode' => 'review'])
            ->assertStatus(200);

        $this->actingAs($user)
            ->getJson("/api/v1/stores/{$store->id}/analytics/staff")
            ->assertStatus(200);

        $this->actingAs($user)
            ->getJson("/api/v1/stores/{$store->id}/analytics/branches")
            ->assertStatus(403)
            ->assertJsonPath('required_plan', 'premium');

        $this->actingAs($user)
            ->getJson("/api/v1/stores/{$store->id}/receipts/export?format=csv")
            ->assertStatus(403)
            ->assertJsonPath('required_plan', 'premium');
    }
}
