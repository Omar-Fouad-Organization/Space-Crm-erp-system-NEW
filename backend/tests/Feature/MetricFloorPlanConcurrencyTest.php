<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\{CrmService, FloorPlans, MetricFloorPlans};
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\IsolatedAccountingMigrations;
use Tests\TestCase;

class MetricFloorPlanConcurrencyTest extends TestCase
{
    use IsolatedAccountingMigrations;

    private function fixture(bool $legacy = false): array
    {
        config(['authorization.enabled' => true]);
        $actor = User::factory()->create(['name' => 'Synthetic metric organizer', 'role' => 'super_admin', 'status' => 'active']);
        $crm = app(CrmService::class);
        $event = $crm->save('exhibitions', ['name' => 'Synthetic metric race', 'start_date' => '2027-01-01',
            'end_date' => '2027-01-03', 'location' => 'Synthetic lab', 'currency' => 'EGP', 'status' => 'planning'], $actor)['id'];
        $payload = ['name' => 'SYNTH-METRIC-RACE', 'exhibition_id' => $event, 'hall' => 'Synthetic hall',
            'size_sqm' => '12.00', 'footprint_width_m' => '3.00', 'footprint_depth_m' => '4.00',
            'price' => '1234.56', 'currency' => 'EGP'];
        $booth = $crm->save('booths', $payload, $actor)['id'];
        if ($legacy) DB::table('booth_layouts')->insert(['booth_id' => $booth, 'x' => 20, 'y' => 30,
            'width' => 100, 'height' => 80, 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
        $hall = ['exhibition_id' => $event, 'hall' => 'Synthetic hall'];
        $state = app(MetricFloorPlans::class)->configure([...$hall, 'expected_version' => 0,
            'width_m' => '50.00', 'depth_m' => '40.00', 'confirm_legacy_archive' => true], $actor);
        return compact('actor', 'event', 'booth', 'payload', 'hall', 'state');
    }

    private function placement(array $f, int $x): array
    {
        return [...$f['hall'], 'expected_version' => $f['state']['plan']['revision'], 'unit' => 'cm',
            'placements' => [['booth_id' => $f['booth'], 'x' => $x, 'y' => 100, 'orientation' => 0,
                'footprint_width_m' => '3.00', 'footprint_depth_m' => '4.00']]];
    }

    private function financialFingerprint(): string
    {
        $rows = [];
        foreach (['deals', 'invoices', 'payments', 'payment_schedules', 'commissions', 'commission_accounts',
            'commission_ledger_entries', 'accounting_journals', 'accounting_outbox'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->all();
        }
        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    private function race(User $actor, array $cases, ?string $releaseFirst = null): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($server);
        $address = 'tcp://'.stream_socket_get_name($server, false);
        $db = config('database.connections.mysql');
        $environment = ['APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'DB_CONNECTION' => 'mysql',
            'DB_URL' => '', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => 'space_crm_test', 'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => $db['password'],
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'GRANULAR_AUTHORIZATION_ENABLED' => 'true'];
        $workers = []; $connections = [];
        try {
            foreach ($cases as $key => $case) {
                $process = new Process([PHP_BINARY, base_path('tests/Support/metric-floorplan-worker.php')], base_path(), $environment);
                $process->setInput(json_encode([...$case, 'worker_key' => $key, 'barrier' => $address, 'user_id' => $actor->id], JSON_THROW_ON_ERROR));
                $process->setTimeout(50); $process->start(); $workers[$key] = $process;
            }
            foreach ($workers as $process) {
                $socket = stream_socket_accept($server, 20); $this->assertNotFalse($socket);
                stream_set_timeout($socket, 20); $ready = trim((string) fgets($socket));
                $this->assertStringStartsWith('ready:', $ready); $key = substr($ready, 6);
                $this->assertArrayHasKey($key, $workers); $connections[$key] = $socket;
            }
            if ($releaseFirst !== null) {
                fwrite($connections[$releaseFirst], "go\n"); $workers[$releaseFirst]->wait();
                $this->assertSame(0, $workers[$releaseFirst]->getExitCode(), $workers[$releaseFirst]->getErrorOutput());
            }
            foreach ($connections as $key => $socket) if ($key !== $releaseFirst) fwrite($socket, "go\n");
            $result = [];
            foreach ($workers as $key => $process) {
                $process->wait(); $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
                $json = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
                $this->assertIsArray($json); $this->assertArrayHasKey('status', $json); $result[$key] = $json['status'];
            }
            return $result;
        } finally {
            foreach ($connections as $socket) fclose($socket); fclose($server);
            foreach ($workers as $process) if ($process->isRunning()) $process->stop();
        }
    }

    public function test_hall_downsize_and_new_placement_cannot_both_commit_against_the_same_revision(): void
    {
        $f = $this->fixture(true); $legacy = DB::table('booth_layouts')->get()->toJson();
        $boothBefore = DB::table('booths')->find($f['booth']); $financial = $this->financialFingerprint();
        $result = $this->race($f['actor'], [
            'place' => ['mode' => 'place', 'payload' => $this->placement($f, 4500)],
            'hall' => ['mode' => 'hall', 'payload' => [...$f['hall'], 'expected_version' => $f['state']['plan']['revision'],
                'width_m' => '40.00', 'depth_m' => '40.00']],
        ]);
        $statuses = array_values($result); sort($statuses); $this->assertSame(['saved', 'stale'], $statuses);
        $state = app(FloorPlans::class)->read($f['event'], $f['hall']['hall'], $f['actor']);
        $this->assertSame($f['state']['plan']['revision'] + 1, $state['plan']['revision']);
        $plan = DB::table('floor_plans')->where('exhibition_id', $f['event'])->first();
        $placed = DB::table('floor_plan_metric_placements')->where('booth_id', $f['booth'])->first();
        if ($result['place'] === 'saved') {
            $this->assertSame(5000, (int) $plan->hall_width_cm); $this->assertNotNull($placed);
            $this->assertSame(4500, (int) $placed->x);
            $this->assertLessThanOrEqual((int) $plan->hall_width_cm, (int) $placed->x + (int) $placed->width);
        } else {
            $this->assertSame(4000, (int) $plan->hall_width_cm); $this->assertNull($placed);
        }
        $this->assertEquals($boothBefore, DB::table('booths')->find($f['booth']));
        $this->assertSame($legacy, DB::table('booth_layouts')->get()->toJson());
        $this->assertSame($financial, $this->financialFingerprint());
    }

    public function test_physical_resize_and_boundary_placement_never_leave_stale_or_oversized_geometry(): void
    {
        $f = $this->fixture(true); $legacy = DB::table('booth_layouts')->get()->toJson();
        $financial = $this->financialFingerprint();
        $result = $this->race($f['actor'], [
            'place' => ['mode' => 'place', 'payload' => $this->placement($f, 4700)],
            'resize' => ['mode' => 'resize', 'booth_id' => $f['booth'], 'payload' => [...$f['payload'],
                'size_sqm' => '20.00', 'footprint_width_m' => '4.00', 'footprint_depth_m' => '5.00']],
        ]);
        $this->assertContains('saved', $result);
        $booth = DB::table('booths')->find($f['booth']);
        $placed = DB::table('floor_plan_metric_placements')->where('booth_id', $f['booth'])->first();
        if ($result['place'] === 'saved') {
            $this->assertSame('invalid', $result['resize']); $this->assertNotNull($placed);
            $this->assertSame(['3.00', '4.00', '12.00'], [$booth->footprint_width_m, $booth->footprint_depth_m, $booth->size_sqm]);
            $this->assertSame([300, 400], [(int) $placed->width, (int) $placed->height]);
            $this->assertSame(5000, (int) $placed->x + (int) $placed->width);
        } else {
            $this->assertSame('saved', $result['resize']); $this->assertContains($result['place'], ['invalid', 'stale']);
            $this->assertNull($placed);
            $this->assertSame(['4.00', '5.00', '20.00'], [$booth->footprint_width_m, $booth->footprint_depth_m, $booth->size_sqm]);
        }
        $this->assertSame('available', $booth->status); $this->assertSame('1234.56', $booth->price);
        $this->assertSame($legacy, DB::table('booth_layouts')->get()->toJson());
        $this->assertSame($financial, $this->financialFingerprint());
    }

    public function test_hall_reassignment_and_first_metric_placement_never_create_cross_hall_orphan_positions(): void
    {
        $f = $this->fixture(); $financial = $this->financialFingerprint();
        app(MetricFloorPlans::class)->configure(['exhibition_id' => $f['event'], 'hall' => 'Synthetic target hall',
            'expected_version' => 0, 'width_m' => '50.00', 'depth_m' => '40.00'], $f['actor']);
        $result = $this->race($f['actor'], [
            'place' => ['mode' => 'place', 'payload' => $this->placement($f, 100)],
            'scope' => ['mode' => 'scope', 'booth_id' => $f['booth'], 'payload' => [...$f['payload'], 'hall' => 'Synthetic target hall']],
        ]);
        $this->assertContains('saved', $result);
        $booth = DB::table('booths')->find($f['booth']);
        $placed = DB::table('floor_plan_metric_placements')->where('booth_id', $f['booth'])->first();
        if ($result['place'] === 'saved') {
            $this->assertSame('invalid', $result['scope']); $this->assertSame('Synthetic hall', $booth->hall);
            $this->assertNotNull($placed); $this->assertSame($f['state']['plan']['id'], $placed->floor_plan_id);
        } else {
            $this->assertSame('saved', $result['scope']); $this->assertContains($result['place'], ['invalid', 'stale', 'not_found']);
            $this->assertSame('Synthetic target hall', $booth->hall); $this->assertNull($placed);
        }
        $target = app(FloorPlans::class)->read($f['event'], 'Synthetic target hall', $f['actor']);
        $this->assertCount(0, $target['data']); $this->assertSame('12.00', $booth->size_sqm);
        $this->assertSame('1234.56', $booth->price); $this->assertSame('available', $booth->status);
        $this->assertDatabaseCount('booth_layouts', 0); $this->assertSame($financial, $this->financialFingerprint());
    }

    public function test_old_repeatable_read_scope_cannot_place_a_booth_after_another_transaction_moves_it(): void
    {
        $f = $this->fixture(); $financial = $this->financialFingerprint();
        app(MetricFloorPlans::class)->configure(['exhibition_id' => $f['event'], 'hall' => 'Synthetic target hall',
            'expected_version' => 0, 'width_m' => '50.00', 'depth_m' => '40.00'], $f['actor']);
        // The placement process holds an old read view while the independent scope writer commits.
        $result = $this->race($f['actor'], [
            'place' => ['mode' => 'place', 'snapshot_booth_id' => $f['booth'], 'payload' => $this->placement($f, 100)],
            'scope' => ['mode' => 'scope', 'booth_id' => $f['booth'], 'payload' => [...$f['payload'], 'hall' => 'Synthetic target hall']],
        ], 'scope');
        $this->assertSame('saved', $result['scope']);
        $this->assertContains($result['place'], ['invalid', 'stale', 'not_found']);
        $this->assertDatabaseMissing('floor_plan_metric_placements', ['booth_id' => $f['booth']]);
        $this->assertDatabaseHas('booths', ['id' => $f['booth'], 'hall' => 'Synthetic target hall',
            'size_sqm' => '12.00', 'price' => '1234.56', 'status' => 'available']);
        $this->assertCount(0, app(FloorPlans::class)->read($f['event'], 'Synthetic hall', $f['actor'])['data']);
        $this->assertSame($financial, $this->financialFingerprint());
    }

    public function test_old_repeatable_read_booth_writer_cannot_move_a_newly_placed_booth_to_another_hall(): void
    {
        $f = $this->fixture(); $financial = $this->financialFingerprint();
        app(MetricFloorPlans::class)->configure(['exhibition_id' => $f['event'], 'hall' => 'Synthetic target hall',
            'expected_version' => 0, 'width_m' => '50.00', 'depth_m' => '40.00'], $f['actor']);
        $result = $this->race($f['actor'], [
            'place' => ['mode' => 'place', 'payload' => $this->placement($f, 100)],
            'scope' => ['mode' => 'scope', 'snapshot_booth_id' => $f['booth'], 'booth_id' => $f['booth'],
                'payload' => [...$f['payload'], 'hall' => 'Synthetic target hall']],
        ], 'place');
        $this->assertSame('saved', $result['place']);
        $this->assertContains($result['scope'], ['invalid', 'stale']);
        $this->assertDatabaseHas('booths', ['id' => $f['booth'], 'hall' => 'Synthetic hall',
            'size_sqm' => '12.00', 'price' => '1234.56', 'status' => 'available']);
        $this->assertDatabaseHas('floor_plan_metric_placements', ['booth_id' => $f['booth'],
            'floor_plan_id' => $f['state']['plan']['id'], 'x' => 100, 'width' => 300, 'height' => 400]);
        $this->assertCount(1, app(FloorPlans::class)->read($f['event'], 'Synthetic hall', $f['actor'])['data']);
        $this->assertCount(0, app(FloorPlans::class)->read($f['event'], 'Synthetic target hall', $f['actor'])['data']);
        $this->assertSame($financial, $this->financialFingerprint());
    }
}
