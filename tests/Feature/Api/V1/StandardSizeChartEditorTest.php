<?php

namespace Tests\Feature\Api\V1;

use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The shop's Standard Size Chart editor (2026-11-30): the column order the owner sets is kept, a renamed column keeps its
 * numbers (its key never changes), a custom column is saved for every size, two columns never share a key, and the
 * chart's own picture is kept. Size and Cut are not columns, so nothing can be placed before them.
 */
class StandardSizeChartEditorTest extends TestCase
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
            'owner_id' => $this->owner->id, 'name' => 'Chart Shop', 'slug' => 'chart-shop',
            'address' => '1 Test St', 'city' => 'Davao', 'province' => 'Davao del Sur', 'status' => 'approved',
        ]);
    }

    public function test_column_order_rename_custom_column_and_picture_are_kept(): void
    {
        $chart = [
            'unit' => 'in',
            // Shoulders moved before Chest; Chest renamed; a custom Sleeve column with no "part" sent.
            'columns' => [
                ['key' => 'shoulders', 'label' => 'Shoulders', 'part' => 'top'],
                ['key' => 'chest', 'label' => 'Chest / Bust', 'part' => 'top'],
                ['key' => 'sleeve', 'label' => 'Sleeve'],
                ['key' => 'sleeve', 'label' => 'Sleeve again', 'part' => 'top'],
            ],
            'rows' => [
                ['size' => 'M', 'cut' => "Men's", 'values' => ['shoulders' => 17.5, 'chest' => 38, 'sleeve' => '24']],
                ['size' => 'M', 'cut' => "Ladies'", 'values' => ['shoulders' => 15, 'chest' => 34]],
                ['size' => '3XL', 'cut' => 'Unisex', 'values' => ['sleeve' => '26']],
            ],
            'images' => ['https://example.test/chart.png'],
        ];

        $this->actingAs($this->owner)->putJson("/api/v1/stores/{$this->store->id}/sizing-standards", ['standard_size_chart' => $chart])
            ->assertOk();

        $saved = $this->actingAs($this->owner)->getJson("/api/v1/stores/{$this->store->id}/sizing-standards")
            ->assertOk()->json('data.standard_size_chart');

        $this->assertSame(['shoulders', 'chest', 'sleeve', 'sleeve_2'], array_column($saved['columns'], 'key'), 'Order kept; a repeated key gets its own');
        $this->assertSame('Chest / Bust', $saved['columns'][1]['label'], 'Renamed column keeps its key');
        $this->assertSame('both', $saved['columns'][2]['part'], 'A column sent without a part is read as both');
        $this->assertEquals(38, $saved['rows'][0]['values']['chest'], 'Numbers stay under the renamed column');
        $this->assertEquals(26, $saved['rows'][2]['values']['sleeve'], 'A custom column is saved for a new size');
        $this->assertCount(3, $saved['rows'], 'Same size with two cuts is two rows');
        $this->assertSame(['https://example.test/chart.png'], $saved['images']);
        $this->assertSame(['M', '3XL'], $saved['enabled_sizes']);
    }

    public function test_reset_goes_back_to_the_default_chart(): void
    {
        $this->actingAs($this->owner)->putJson("/api/v1/stores/{$this->store->id}/sizing-standards", [
            'standard_size_chart' => ['unit' => 'cm', 'columns' => [['key' => 'chest', 'label' => 'Chest']], 'rows' => [['size' => 'M', 'values' => ['chest' => 96.5]]]],
        ])->assertOk();
        $this->actingAs($this->owner)->putJson("/api/v1/stores/{$this->store->id}/sizing-standards", ['reset_chart' => true])->assertOk();

        $this->assertNull($this->store->fresh()->standard_size_chart);
        $chart = $this->actingAs($this->owner)->getJson("/api/v1/stores/{$this->store->id}/sizing-standards")->json('data.standard_size_chart');
        $this->assertTrue($chart['is_default']);
        $this->assertSame([], $chart['images']);
    }

    public function test_customer_guide_can_use_system_or_shop_diagrams_and_keeps_legacy_photos_visible(): void
    {
        $endpoint = "/api/v1/stores/{$this->store->id}/sizing-standards";
        $this->actingAs($this->owner)->getJson($endpoint)->assertOk()
            ->assertJsonPath('data.size_guide.diagram_mode', 'system');

        $guide = ['images' => ['https://example.test/guide.png'], 'diagram_mode' => 'shop'];
        $this->actingAs($this->owner)->putJson($endpoint, ['size_guide' => $guide])->assertOk()
            ->assertJsonPath('data.size_guide.diagram_mode', 'shop');

        unset($guide['diagram_mode']);
        $this->actingAs($this->owner)->putJson($endpoint, ['size_guide' => $guide])->assertOk()
            ->assertJsonPath('data.size_guide.diagram_mode', 'both');

        $this->actingAs($this->owner)->putJson($endpoint, ['size_guide' => ['images' => []]])->assertOk()
            ->assertJsonPath('data.size_guide.diagram_mode', 'system');
    }
}
