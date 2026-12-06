<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\{CommissionLedger, CrmService};
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\{Artisan, DB};
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CommissionConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function tearDown(): void
    {
        // Only this TestCase-guarded disposable schema. Never disable immutable triggers
        // or delete ledger entries; a populated live ledger's rollback must refuse.
        if (isset($this->app) && $this->app && DB::selectOne('SELECT DATABASE() AS name')->name === 'space_crm_test'
            && config('database.connections.mysql.host') === '127.0.0.1' && app()->environment('testing')) Artisan::call('migrate:fresh', ['--force' => true]);
        parent::tearDown();
        \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
    }

    private function race(array $commands): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0'); $this->assertNotFalse($server);
        $barrier = 'tcp://'.stream_socket_get_name($server, false); $db = config('database.connections.mysql');
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_URL' => '', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => 'space_crm_test', 'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => $db['password'], 'CACHE_STORE' => 'array'];
        $workers = []; $connections = [];
        try {
            foreach ($commands as $command) {
                $p = new Process([PHP_BINARY, base_path('tests/Support/commission-receipt-worker.php')], base_path(), $env);
                $p->setInput(json_encode(['barrier' => $barrier, ...$command], JSON_THROW_ON_ERROR)); $p->setTimeout(45); $p->start(); $workers[] = $p;
            }
            foreach ($workers as $p) { $c = stream_socket_accept($server, 20); $this->assertNotFalse($c); stream_set_timeout($c, 10); $this->assertSame("ready\n", fgets($c)); $connections[] = $c; }
            foreach ($connections as $c) fwrite($c, "go\n");
            foreach ($workers as $p) { $p->wait(); $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput()); $this->assertSame('posted', trim($p->getOutput())); }
        } finally { foreach ($connections as $c) fclose($c); fclose($server); foreach ($workers as $p) if ($p->isRunning()) $p->stop(); }
    }

    public function test_concurrent_receipts_and_duplicate_workers_use_current_locked_balances(): void
    {
        config(['authorization.enabled' => true, 'commission_ledger.enabled' => true, 'commission_ledger.new_deals_enabled' => true]);
        $admin = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        $sales = User::factory()->create(['role' => 'sales', 'status' => 'active']); $crm = app(CrmService::class);
        $client = $crm->save('clients', ['name' => 'Synthetic race', 'contact_person' => 'Synthetic', 'email' => 'race@example.test', 'type' => 'exhibitor', 'status' => 'active'], $admin);
        $expo = $crm->save('exhibitions', ['name' => 'Synthetic race', 'location' => 'Test', 'start_date' => now()->addDays(10)->toDateString(), 'end_date' => now()->addDays(12)->toDateString(), 'currency' => 'EGP', 'status' => 'planning'], $admin);
        $booth = $crm->save('booths', ['name' => 'Synthetic race', 'exhibition_id' => $expo['id'], 'size_sqm' => '20', 'price' => '1000', 'currency' => 'EGP'], $admin);
        $deal = $crm->save('deals', ['name' => 'Synthetic race', 'client_id' => $client['id'], 'exhibition_id' => $expo['id'], 'booth_id' => $booth['id'], 'type' => 'booth', 'salesperson_id' => $sales->id, 'amount' => '1000', 'base_price' => '1000', 'currency' => 'EGP', 'status' => 'closed_won', 'commission_percentage' => '5'], $admin);
        $schedule = $crm->save('payment_schedules', ['name' => 'Synthetic race', 'deal_id' => $deal['id'], 'amount' => '1000', 'due_date' => now()->toDateString()], $admin);
        $commands = [];
        foreach (['400', '600'] as $amount) $commands[] = ['actor' => $admin->id, 'receipt' => ['name' => 'RACE-'.$amount, 'payment_schedule_id' => $schedule['id'], 'amount' => $amount, 'paid_date' => now()->toDateString(), 'method' => 'cash']];
        $this->race($commands);
        $account = app(CommissionLedger::class)->account($deal['id']);
        $this->assertSame(5000, app(CommissionLedger::class)->balances($account->id)['earned_delta']);
        $this->assertDatabaseCount('payments', 2);
        $payment = DB::table('payments')->first();
        $this->race([['actor' => $admin->id, 'payment_id' => $payment->id], ['actor' => $admin->id, 'payment_id' => $payment->id]]);
        $this->assertSame(2, DB::table('commission_ledger_entries')->where('kind', 'accrual')->count());
        $this->assertSame(5000, app(CommissionLedger::class)->balances($account->id)['earned_delta']);
    }
}
