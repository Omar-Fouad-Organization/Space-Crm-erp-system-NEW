<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CrmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Storage};
use Tests\Support\SalesLedgerFixture;
use Tests\TestCase;

class MetricFloorPlansTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        config(['authorization.enabled' => true]);
        $actor = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        $event = app(CrmService::class)->save('exhibitions', ['name' => 'Synthetic measured event', 'start_date' => '2027-01-01', 'end_date' => '2027-01-03',
            'location' => 'Synthetic laboratory', 'currency' => 'EGP', 'status' => 'planning'], $actor)['id'];
        $this->actingAs($actor);
        return [$actor, $event];
    }

    private function booth(User $actor, int $event, string $name = 'SYNTH-METRIC', string $hall = 'Hall A', array $extra = []): array
    {
        return app(CrmService::class)->save('booths', ['name' => $name, 'exhibition_id' => $event, 'hall' => $hall,
            'size_sqm' => '12.00', 'footprint_width_m' => '3.00', 'footprint_depth_m' => '4.00', 'price' => '1234.56', 'currency' => 'EGP', ...$extra], $actor);
    }

    private function hall(int $event, array $extra = []): array
    {
        return ['exhibition_id' => $event, 'hall' => 'Hall A', 'expected_version' => 0, 'width_m' => '50.00', 'depth_m' => '40.00', ...$extra];
    }

    private function layout(int $event, array $placements = [], array $extra = []): array
    {
        return ['exhibition_id' => $event, 'hall' => 'Hall A', 'expected_version' => 1, 'unit' => 'cm', 'placements' => $placements, ...$extra];
    }

    private function placement(int $id, array $extra = []): array
    {
        return ['booth_id' => $id, 'x' => 100, 'y' => 100, 'orientation' => 0, ...$extra];
    }

    public function test_hall_can_be_configured_before_any_booths_without_guessed_dimensions_or_publication(): void
    {
        [$actor, $event] = $this->fixture();
        $this->getJson('/api/workspace/floorplan/plan?exhibition_id='.$event.'&hall=Hall%20A')->assertOk()
            ->assertJsonPath('plan.drawing_mode', 'legacy')->assertJsonPath('plan.hall_width_m', null)->assertJsonPath('plan.legacy_reference', null);
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [], ['expected_version' => 0]))->assertConflict();
        $this->assertDatabaseCount('floor_plans', 0);
        $this->postJson('/api/workspace/floorplan/hall', $this->hall($event))->assertOk()->assertJsonPath('plan.drawing_mode', 'metric')
            ->assertJsonPath('plan.metric_scale', 100)->assertJsonPath('plan.hall_width_m', '50.00')->assertJsonPath('plan.hall_depth_m', '40.00')
            ->assertJsonPath('plan.width', 5000)->assertJsonPath('plan.height', 4000)->assertJsonPath('plan.revision', 1)->assertJsonCount(0, 'data');
        $this->getJson('/api/workspace/floorplan/halls?exhibition_id='.$event)->assertOk()->assertJsonPath('data.0', 'Hall A');
        $this->assertDatabaseCount('booths', 0); $this->assertDatabaseCount('floor_plan_metric_placements', 0);
        $this->getJson('/api/public/floorplans')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_hall_list_and_configure_preserve_exact_raw_and_unicode_scopes(): void
    {
        [$actor, $event] = $this->fixture(); $halls = ['A', 'a', 'A ', 'القاعة الرئيسية'];
        foreach ($halls as $i => $hall) {
            $this->booth($actor, $event, 'SYNTH-HALL-'.$i, $hall);
            $this->postJson('/api/workspace/floorplan/hall', $this->hall($event, ['hall' => $hall]))->assertOk()->assertJsonPath('plan.hall', $hall);
        }
        $actual = $this->getJson('/api/workspace/floorplan/halls?exhibition_id='.$event)->assertOk()->json('data');
        $this->assertCount(4, $actual); foreach ($halls as $hall) $this->assertContains($hall, $actual);
        $this->assertDatabaseCount('floor_plans', 4);
        $this->postJson('/api/workspace/floorplan/hall', $this->hall($event, ['hall' => 'A ', 'expected_version' => 1, 'width_m' => '60']))->assertOk()->assertJsonPath('plan.revision', 2);
        $this->getJson('/api/workspace/floorplan/plan?exhibition_id='.$event.'&hall=A')->assertJsonPath('plan.revision', 1);
    }

    public function test_legacy_conversion_requires_confirmation_and_preserves_original_columns_and_approved_snapshot(): void
    {
        Storage::fake('local'); [$actor, $event] = $this->fixture(); $b = $this->booth($actor, $event);
        $legacy = ['booth_id' => $b['id'], 'x' => 20, 'y' => 30, 'width' => 100, 'height' => 60];
        $this->putJson('/api/workspace/floorplan/plan', ['exhibition_id' => $event, 'hall' => 'Hall A', 'expected_version' => 0, 'placements' => [$legacy]])->assertOk();
        $this->post('/api/workspace/floorplan/background', ['exhibition_id' => $event, 'hall' => 'Hall A', 'expected_version' => 1, 'file' => UploadedFile::fake()->image('legacy.png', 600, 400)])->assertOk();
        config(['floorplan.public_enabled' => true]);
        $this->postJson('/api/workspace/floorplan/publish', ['exhibition_id' => $event, 'hall' => 'Hall A', 'expected_version' => 2, 'confirm_publication' => true])->assertOk();
        $before = (array) DB::table('booth_layouts')->first(); $published = DB::table('floor_plans')->value('published_snapshot');
        $this->postJson('/api/workspace/floorplan/hall', $this->hall($event, ['expected_version' => 2]))->assertUnprocessable();
        $this->assertSame($before, (array) DB::table('booth_layouts')->first());
        $r = $this->postJson('/api/workspace/floorplan/hall', $this->hall($event, ['expected_version' => 2, 'confirm_legacy_archive' => true]))->assertOk()
            ->assertJsonPath('plan.revision', 3)->assertJsonPath('plan.legacy_reference.placements.0.x', 20)->assertJsonMissingPath('plan.legacy_reference.background_path')->assertJsonCount(0, 'data');
        $after = (array) DB::table('booth_layouts')->first(); unset($before['archived_floor_plan_id'], $after['archived_floor_plan_id']); $this->assertSame($before, $after);
        $this->assertNotNull(DB::table('booth_layouts')->value('archived_floor_plan_id'));
        $this->assertSame($published, DB::table('floor_plans')->value('published_snapshot'));
        $this->get('/api/'.$r->json('plan.legacy_reference.background_url'))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->getJson('/api/workspace/floorplan')->assertOk()->assertJsonCount(0, 'data');
        $this->putJson('/api/workspace/floorplan/plan', ['exhibition_id' => $event, 'hall' => 'Unrelated hall', 'expected_version' => 0, 'placements' => [$legacy]])->assertNotFound();
        $this->putJson('/api/workspace/floorplan/plan', ['exhibition_id' => $event, 'hall' => 'Hall A', 'expected_version' => 3, 'placements' => []])->assertConflict();
        $this->putJson('/api/workspace/floorplan', [...$legacy, 'expected_version' => 3])->assertConflict();
        $this->getJson('/api/public/floorplans')->assertJsonPath('data.0.width', 1000)->assertJsonPath('data.0.booths.0.x', 20);
    }

    public function test_normal_http_booth_create_and_update_preserve_raw_hall_without_disabling_other_field_trimming(): void
    {
        [$actor, $event] = $this->fixture();
        $this->postJson('/api/workspace/floorplan/hall', $this->hall($event, ['hall' => 'A ']))->assertOk();
        $payload = ['name' => '  SYNTH-RAW-HALL  ', 'exhibition_id' => $event, 'hall' => 'A ', 'size_sqm' => '12.00',
            'footprint_width_m' => '3.00', 'footprint_depth_m' => '4.00', 'price' => '1234.56', 'currency' => 'EGP'];
        $id = $this->postJson('/api/records/booths', $payload)->assertCreated()->assertJsonPath('data.hall', 'A ')
            ->assertJsonPath('data.name', 'SYNTH-RAW-HALL')->json('data.id');
        $this->putJson('/api/records/booths/'.$id, [...$payload, 'notes' => '  Synthetic trimmed note  '])->assertOk()
            ->assertJsonPath('data.hall', 'A ')->assertJsonPath('data.notes', 'Synthetic trimmed note');
        $this->getJson('/api/workspace/floorplan/halls?exhibition_id='.$event)->assertOk()->assertJsonPath('data.0', 'A ');
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [$this->placement($id)], ['hall' => 'A ']))->assertOk()
            ->assertJsonPath('plan.hall', 'A ')->assertJsonPath('data.0.booth_id', $id);
        $this->assertDatabaseHas('booths', ['id' => $id, 'hall' => 'A ', 'name' => 'SYNTH-RAW-HALL']);
    }

    public function test_canonical_footprints_orientation_and_centimetre_precision_are_authoritative(): void
    {
        [$actor, $event] = $this->fixture(); $b = $this->booth($actor, $event, extra: ['size_sqm' => '12.07', 'footprint_width_m' => '3.01', 'footprint_depth_m' => '4.01']);
        $before = DB::table('booths')->find($b['id']); $this->postJson('/api/workspace/floorplan/hall', $this->hall($event))->assertOk();
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [$this->placement($b['id'], ['x' => 99, 'orientation' => 90, 'footprint_width_m' => '3.01', 'footprint_depth_m' => '4.01'])]))->assertOk()
            ->assertJsonPath('data.0.x', 99)->assertJsonPath('data.0.width', 401)->assertJsonPath('data.0.height', 301)->assertJsonPath('data.0.orientation', 90)->assertJsonPath('plan.revision', 2);
        $this->assertEquals($before, DB::table('booths')->find($b['id']));
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [$this->placement($b['id'])]))->assertConflict();
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [$this->placement($b['id'], ['width' => 10])], ['expected_version' => 2]))->assertUnprocessable();
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [], ['expected_version' => 2, 'unit' => 'm']))->assertUnprocessable();
    }

    public function test_missing_or_partial_dimensions_do_not_create_guessed_metric_geometry(): void
    {
        [$actor, $event] = $this->fixture(); $b = $this->booth($actor, $event, extra: ['footprint_width_m' => null, 'footprint_depth_m' => null]);
        $this->postJson('/api/workspace/floorplan/hall', $this->hall($event))->assertOk();
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [$this->placement($b['id'])]))->assertUnprocessable();
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [$this->placement($b['id'], ['footprint_width_m' => '3'])]))->assertUnprocessable();
        $this->assertDatabaseCount('floor_plan_metric_placements', 0); $this->assertDatabaseHas('floor_plans', ['revision' => 1]);
        $this->assertDatabaseHas('booths', ['id' => $b['id'], 'footprint_width_m' => null, 'footprint_depth_m' => null]);
    }

    public function test_resize_uses_existing_commercial_rules_and_same_transaction_collision_rollback(): void
    {
        [$actor, $event] = $this->fixture(); $b = $this->booth($actor, $event);
        $this->postJson('/api/workspace/floorplan/hall', $this->hall($event))->assertOk();
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [$this->placement($b['id'], ['footprint_width_m' => '4', 'footprint_depth_m' => '5'])]))->assertOk()
            ->assertJsonPath('data.0.width', 400)->assertJsonPath('data.0.height', 500)->assertJsonPath('data.0.size_sqm', '20.00')->assertJsonPath('plan.revision', 2);
        $this->assertDatabaseHas('booths', ['id' => $b['id'], 'size_sqm' => '20.00', 'footprint_width_m' => '4.00', 'footprint_depth_m' => '5.00', 'price' => '1234.56', 'status' => 'available']);
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [$this->placement($b['id'], ['footprint_width_m' => '5', 'footprint_depth_m' => '6'])],
            ['expected_version' => 2, 'keepouts' => [['x' => 100, 'y' => 100, 'width' => 10, 'height' => 10, 'label' => 'Synthetic aisle']]]))->assertUnprocessable();
        $this->assertDatabaseHas('booths', ['id' => $b['id'], 'size_sqm' => '20.00']); $this->assertDatabaseHas('floor_plans', ['revision' => 2]);
        $this->assertDatabaseCount('accounting_outbox', 0); $this->assertDatabaseCount('deals', 0);
    }

    public function test_green_life_minimum_and_sold_or_contracted_booths_cannot_be_resized(): void
    {
        $f = new SalesLedgerFixture; $this->actingAs($f->maker); $deal = DB::table('deals')->find($f->deal); $id = $deal->booth_id;
        $before = []; foreach (['booths', 'deals', 'payment_schedules', 'invoices', 'payments', 'commissions', 'accounting_journals'] as $table) $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        $this->postJson('/api/workspace/floorplan/hall', $this->hall($deal->exhibition_id, ['hall' => '']))->assertOk();
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($deal->exhibition_id, [$this->placement($id, ['footprint_width_m' => '4', 'footprint_depth_m' => '5'])], ['hall' => '']))->assertUnprocessable();
        foreach ($before as $table => $value) $this->assertSame($value, DB::table($table)->orderBy('id')->get()->toJson(), $table);
        $this->assertDatabaseCount('floor_plan_metric_placements', 0);
        config(['booth_policy.configuration_authorized' => true]);
        $this->artisan('booths:configure-green-life-policy', ['exhibition' => $deal->exhibition_id, '--reviewed-by' => $f->maker->id, '--reason' => 'Synthetic metric policy review', '--activate' => true])->assertSuccessful();
        $b = $this->booth($f->maker, $deal->exhibition_id, 'SYNTH-STANDARD', '');
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($deal->exhibition_id, [$this->placement($b['id'], ['footprint_width_m' => '2', 'footprint_depth_m' => '6'])], ['hall' => '']))->assertUnprocessable();
        $this->assertDatabaseHas('booths', ['id' => $b['id'], 'size_sqm' => '12.00', 'footprint_width_m' => '3.00']);
    }

    public function test_external_physical_edit_invalidates_unplaced_hall_revision_and_cannot_overwrite_a_placed_footprint(): void
    {
        [$actor, $event] = $this->fixture(); $b = $this->booth($actor, $event); $this->postJson('/api/workspace/floorplan/hall', $this->hall($event))->assertOk();
        $payload = ['name' => $b['name'], 'exhibition_id' => $event, 'hall' => 'Hall A', 'size_sqm' => '20', 'footprint_width_m' => '4', 'footprint_depth_m' => '5', 'price' => $b['price'], 'currency' => 'EGP'];
        $this->putJson('/api/records/booths/'.$b['id'], $payload)->assertOk();
        $this->assertDatabaseHas('floor_plans', ['revision' => 2]);
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [$this->placement($b['id'], ['footprint_width_m' => '3', 'footprint_depth_m' => '4'])]))->assertConflict();
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [$this->placement($b['id'])], ['expected_version' => 2]))->assertOk()->assertJsonPath('plan.revision', 3);
        $this->putJson('/api/records/booths/'.$b['id'], [...$payload, 'size_sqm' => '30', 'footprint_width_m' => '5', 'footprint_depth_m' => '6'])->assertUnprocessable();
        $this->putJson('/api/records/booths/'.$b['id'], [...$payload, 'notes' => 'Synthetic unrelated edit'])->assertOk();
        $this->assertDatabaseHas('floor_plans', ['revision' => 3]);
    }

    public function test_bounds_overlaps_keepouts_and_shrinking_are_checked_without_rescaling(): void
    {
        [$actor, $event] = $this->fixture(); $a = $this->booth($actor, $event); $b = $this->booth($actor, $event, 'SYNTH-SECOND');
        $this->postJson('/api/workspace/floorplan/hall', $this->hall($event))->assertOk();
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [$this->placement($a['id']), $this->placement($b['id'], ['x' => 399])]))->assertUnprocessable();
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [$this->placement($a['id'], ['x' => 4701])]))->assertUnprocessable();
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [$this->placement($a['id'], ['x' => 4700])]))->assertOk()->assertJsonPath('data.0.x', 4700);
        $this->postJson('/api/workspace/floorplan/hall', $this->hall($event, ['expected_version' => 2, 'width_m' => '49.99']))->assertUnprocessable();
        $this->assertDatabaseHas('floor_plans', ['hall_width_cm' => 5000, 'revision' => 2]);
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [], ['expected_version' => 2, 'keepouts' => [['x' => 4900, 'y' => 0, 'width' => 100, 'height' => 20, 'label' => 'Exit']]]))->assertOk();
        $this->postJson('/api/workspace/floorplan/hall', $this->hall($event, ['expected_version' => 3, 'width_m' => '49']))->assertUnprocessable();
    }

    public function test_metric_background_upload_preserves_hall_dimensions_and_snapshot_is_explicit(): void
    {
        Storage::fake('local'); [$actor, $event] = $this->fixture(); $b = $this->booth($actor, $event);
        $this->postJson('/api/workspace/floorplan/hall', $this->hall($event))->assertOk();
        $this->post('/api/workspace/floorplan/background', ['exhibition_id' => $event, 'hall' => 'Hall A', 'expected_version' => 1, 'file' => UploadedFile::fake()->image('portrait.png', 300, 900)])->assertOk()
            ->assertJsonPath('plan.width', 5000)->assertJsonPath('plan.height', 4000)->assertJsonPath('plan.hall_width_m', '50.00');
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [$this->placement($b['id'])], ['expected_version' => 2]))->assertOk();
        $this->getJson('/api/public/floorplans')->assertJsonCount(0, 'data');
        config(['floorplan.public_enabled' => true]); $this->getJson('/api/public/floorplans')->assertJsonCount(0, 'data');
        $this->postJson('/api/workspace/floorplan/publish', ['exhibition_id' => $event, 'hall' => 'Hall A', 'expected_version' => 3, 'confirm_publication' => true])->assertOk();
        $this->getJson('/api/public/floorplans')->assertJsonPath('data.0.coordinate_system', 'cm')->assertJsonPath('data.0.width', 5000)
            ->assertJsonPath('data.0.booths.0.width', 300)->assertJsonMissingPath('data.0.booths.0.price');
    }

    public function test_layout_action_and_exhibition_scope_do_not_grant_inventory_resize_authority(): void
    {
        [$actor, $event] = $this->fixture(); $b = $this->booth($actor, $event);
        $this->postJson('/api/workspace/floorplan/hall', $this->hall($event))->assertOk();
        $viewer = User::factory()->create(['role' => 'finance', 'status' => 'active']);
        $this->actingAs($viewer)->postJson('/api/workspace/floorplan/hall', $this->hall($event, ['expected_version' => 1]))->assertForbidden();
        $ops = User::factory()->create(['role' => 'operations', 'status' => 'active', 'all_exhibitions' => true, 'authorization_scoped' => true]);
        DB::table('user_permission_overrides')->insert(['user_id' => $ops->id, 'permission' => 'booths.edit', 'allowed' => false, 'granted_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($ops)->putJson('/api/workspace/floorplan/metric', $this->layout($event, [$this->placement($b['id'])]))->assertOk();
        $this->putJson('/api/workspace/floorplan/metric', $this->layout($event, [$this->placement($b['id'], ['footprint_width_m' => '4', 'footprint_depth_m' => '5'])], ['expected_version' => 2]))->assertForbidden();
        $this->assertDatabaseHas('booths', ['id' => $b['id'], 'footprint_width_m' => '3.00']);
        $other = User::factory()->create(['role' => 'operations', 'status' => 'active', 'all_exhibitions' => false, 'authorization_scoped' => true]);
        $this->actingAs($other)->getJson('/api/workspace/floorplan/halls?exhibition_id='.$event)->assertNotFound();
        $this->postJson('/api/workspace/floorplan/hall', $this->hall($event))->assertNotFound();
    }

    public function test_archived_legacy_row_never_changes_when_unplaced_booth_is_reassigned(): void
    {
        [$actor, $event] = $this->fixture(); $b = $this->booth($actor, $event);
        $legacy = ['exhibition_id' => $event, 'hall' => 'Hall A', 'expected_version' => 0, 'placements' => [['booth_id' => $b['id'], 'x' => 20, 'y' => 20, 'width' => 100, 'height' => 60]]];
        $this->putJson('/api/workspace/floorplan/plan', $legacy)->assertOk();
        $this->postJson('/api/workspace/floorplan/hall', $this->hall($event, ['expected_version' => 1, 'confirm_legacy_archive' => true]))->assertOk();
        $before = DB::table('booth_layouts')->get()->toJson();
        $payload = ['name' => $b['name'], 'exhibition_id' => $event, 'hall' => 'Other hall', 'size_sqm' => '12', 'footprint_width_m' => '3', 'footprint_depth_m' => '4', 'price' => $b['price'], 'currency' => 'EGP'];
        $this->putJson('/api/records/booths/'.$b['id'], $payload)->assertOk();
        $this->putJson('/api/workspace/floorplan/plan', [...$legacy, 'hall' => 'Other hall'])->assertConflict();
        $this->assertSame($before, DB::table('booth_layouts')->get()->toJson());
        $this->getJson('/api/workspace/floorplan/plan?exhibition_id='.$event.'&hall=Hall%20A')->assertJsonPath('plan.legacy_reference.placements.0.name', 'SYNTH-METRIC');
    }

    public function test_invalid_metres_precision_units_and_unknown_financial_fields_are_rejected(): void
    {
        [$actor, $event] = $this->fixture();
        foreach (['0', '-1', '1.001', '1e2', '10000'] as $value) $this->postJson('/api/workspace/floorplan/hall', $this->hall($event, ['width_m' => $value]))->assertUnprocessable();
        $this->postJson('/api/workspace/floorplan/hall', $this->hall($event, ['price' => '0']))->assertUnprocessable();
        $this->assertDatabaseCount('floor_plans', 0);
    }
}
