<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\{CommissionLedger, CommissionMath, CommissionOperations, CrmService, WorkflowService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommissionLedgerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $manager;
    private User $sales;

    protected function setUp(): void
    {
        parent::setUp();
        config(['authorization.enabled' => true, 'commission_ledger.enabled' => true,
            'commission_ledger.new_deals_enabled' => true, 'commission_ledger.payouts_enabled' => true,
            'commission_ledger.historical_baselines_enabled' => true]);
        $this->admin = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        $this->manager = User::factory()->create(['role' => 'management', 'status' => 'active']);
        $this->sales = User::factory()->create(['role' => 'sales', 'status' => 'active']);
    }

    private function fixture(string $gross = '800000', array $terms = [], string $currency = 'EGP'): array
    {
        $crm = app(CrmService::class);
        $client = $crm->save('clients', ['name' => 'Synthetic commission client', 'contact_person' => 'Synthetic contact', 'email' => Str::uuid().'@example.test', 'type' => 'exhibitor', 'status' => 'active'], $this->admin);
        $expo = $crm->save('exhibitions', ['name' => 'Synthetic event', 'location' => 'Cairo', 'start_date' => now()->addMonths(10)->toDateString(), 'end_date' => now()->addMonths(11)->toDateString(), 'status' => 'planning', 'currency' => $currency], $this->admin);
        $booth = $crm->save('booths', ['name' => 'Synthetic booth', 'exhibition_id' => $expo['id'], 'size_sqm' => '20', 'price' => $gross, 'currency' => $currency], $this->admin);
        $deal = $crm->save('deals', ['name' => 'Synthetic cash commission', 'client_id' => $client['id'], 'exhibition_id' => $expo['id'], 'booth_id' => $booth['id'], 'type' => 'booth', 'amount' => $gross, 'base_price' => $gross, 'discount_percentage' => '0', 'tax_percentage' => '0', 'commission_percentage' => '5', 'status' => 'closed_won', 'currency' => $currency, ...$terms], $this->sales);
        $schedule = $crm->save('payment_schedules', ['name' => 'Synthetic installments', 'deal_id' => $deal['id'], 'amount' => $gross, 'due_date' => now()->addMonths(8)->toDateString()], $this->admin);
        return ['deal' => $deal, 'schedule' => $schedule, 'account' => app(CommissionLedger::class)->account($deal['id'])];
    }

    public function test_creator_earns_commission_when_another_employee_records_payment(): void
    {
        $f = $this->fixture('1000');
        $ledger = app(CommissionLedger::class);
        $account = $f['account'];
        $this->assertDatabaseHas('deals', ['id' => $f['deal']['id'], 'created_by' => $this->sales->id, 'salesperson_id' => $this->sales->id]);
        $this->assertSame($this->sales->id, $account->original_salesperson_id);
        $this->assertSame(0, $ledger->balances($account->id, $this->sales->id)['earned_delta']);
        $this->receipt($f, '400');
        $this->assertSame(2000, $ledger->balances($account->id, $this->sales->id)['earned_delta']);
        $this->receipt($f, '600');
        $this->assertSame(5000, $ledger->balances($account->id, $this->sales->id)['earned_delta']);
        $this->assertSame(0, $ledger->balances($account->id, $this->admin->id)['earned_delta']);
    }

    private function receipt(array $f, string $amount): object
    {
        $p = app(CrmService::class)->save('payments', ['name' => 'Synthetic receipt '.Str::uuid(), 'payment_schedule_id' => $f['schedule']['id'], 'amount' => $amount, 'paid_date' => now()->toDateString(), 'method' => 'cash'], $this->admin);
        return DB::table('payments')->find($p['id']);
    }

    private function dealInput(int $id): array
    {
        return array_intersect_key((array) DB::table('deals')->find($id), config('crm.resources.deals.fields'));
    }

    private function correction(array $f, string $kind, string $amount, ?object $receipt = null): object
    {
        $w = app(WorkflowService::class)->request(['kind' => $kind, 'deal_id' => $f['deal']['id'], 'amount' => $amount,
            'reason' => 'Synthetic independently reviewed correction', ...($receipt ? ['payment_id' => $receipt->id] : ['payment_schedule_id' => $f['schedule']['id']])], $this->admin);
        app(WorkflowService::class)->review($w['id'], ['decision' => 'approved', 'review_note' => 'Reviewed synthetic source evidence'], $this->manager);
        return DB::table('workflow_requests')->find($w['id']);
    }

    private function command(array $f, string $kind, string $amount, array $extra = []): array
    {
        $request = app(CommissionOperations::class)->request(['kind' => $kind, 'account_id' => $f['account']->id, 'salesperson_id' => $this->sales->id,
            'amount' => $amount, 'reason' => 'Synthetic reviewed commission operation', 'idempotency_key' => (string) Str::uuid(), ...$extra], $this->admin);
        return app(CommissionOperations::class)->review($request['id'], ['decision' => 'approved', 'review_note' => 'Independent synthetic compensation review'], $this->manager);
    }

    public function test_required_example_receipt_linked_refund_and_replay(): void
    {
        $f = $this->fixture();
        $invoice = app(CrmService::class)->save('invoices', ['name' => 'SYNTHETIC-INVOICE', 'deal_id' => $f['deal']['id'], 'due_date' => now()->toDateString()], $this->admin);
        $invoiceBefore = DB::table('invoices')->find($invoice['id']);
        $p = $this->receipt($f, '100000');
        $this->assertSame(500000, app(CommissionLedger::class)->balances($f['account']->id)['earned_delta']);
        $this->receipt($f, '200000');
        $w = $this->correction($f, 'refund', '80000', $p);
        app(CommissionLedger::class)->receipt($p, $this->admin->id);
        app(CommissionLedger::class)->adjustment($w, $this->admin->id);
        $this->assertSame(1100000, app(CommissionLedger::class)->balances($f['account']->id)['earned_delta']);
        $this->assertSame(2, DB::table('payments')->count());
        $this->assertSame(1, DB::table('commission_ledger_entries')->where('kind', 'reversal')->count());
        $this->assertEquals($invoiceBefore, DB::table('invoices')->find($invoice['id']));
    }

    public function test_eight_monthly_installments_and_final_rounding(): void
    {
        $f = $this->fixture('100.00');
        DB::table('payment_schedules')->where('id', $f['schedule']['id'])->delete();
        for ($i = 0; $i < 8; $i++) {
            $f['schedule'] = app(CrmService::class)->save('payment_schedules', ['name' => 'Month '.($i + 1), 'deal_id' => $f['deal']['id'], 'amount' => '12.50', 'due_date' => now()->addMonths($i + 1)->toDateString()], $this->admin);
            $this->receipt($f, '12.50');
        }
        $this->assertSame(500, app(CommissionLedger::class)->balances($f['account']->id)['earned_delta']);
        $this->assertSame('0.59', DB::table('commission_ledger_entries')->where('kind', 'accrual')->orderByDesc('id')->value('earned_delta'));
    }

    public function test_partial_then_full_refund_after_payout_keeps_history_and_clawback(): void
    {
        $f = $this->fixture('1000'); $p = $this->receipt($f, '1000');
        $this->command($f, 'approve', '50');
        $this->command($f, 'payout', '50', ['method' => 'bank_transfer', 'reference' => 'SYNTHETIC-'.Str::uuid(), 'paid_date' => now()->toDateString()]);
        $this->correction($f, 'refund', '200', $p);
        $lots = app(CommissionLedger::class)->lots($f['account']->id);
        $this->assertSame(1000, array_sum(array_column($lots, 'clawback')));
        $this->correction($f, 'receipt_reversal', '800', $p);
        $lots = app(CommissionLedger::class)->lots($f['account']->id);
        $this->assertSame(5000, array_sum(array_column($lots, 'clawback')));
        $this->command($f, 'recovery', '50', ['method' => 'cash', 'reference' => 'SYNTHETIC-'.Str::uuid(), 'paid_date' => now()->toDateString()]);
        $this->assertSame(0, array_sum(array_column(app(CommissionLedger::class)->lots($f['account']->id), 'clawback')));
        $this->assertSame('1000.00', DB::table('payments')->find($p->id)->amount);
        $this->assertSame(5000, app(CommissionLedger::class)->balances($f['account']->id)['cash_paid_delta']);
    }

    public function test_credit_notes_reduce_only_unearned_potential(): void
    {
        $f = $this->fixture('1000');
        $this->correction($f, 'credit_note', '200');
        $this->receipt($f, '300');
        $this->correction($f, 'credit_note', '100');
        $this->receipt($f, '400');
        $b = app(CommissionLedger::class)->balances($f['account']->id);
        $this->assertSame(3500, $b['potential_delta']);
        $this->assertSame(3500, $b['earned_delta']);
        $this->assertSame(0, DB::table('commission_ledger_entries')->where('kind', 'reversal')->count());
    }

    public function test_vat_discount_and_currencies_are_separate(): void
    {
        $f = $this->fixture('1026', ['base_price' => '1000', 'discount_percentage' => '10', 'tax_percentage' => '14']);
        $this->receipt($f, '513');
        $usd = $this->fixture('1000', [], 'USD'); $this->receipt($usd, '100');
        $this->assertSame(4500, app(CommissionLedger::class)->balances($f['account']->id)['potential_delta']);
        $this->assertSame(2250, app(CommissionLedger::class)->balances($f['account']->id)['earned_delta']);
        $this->assertSame(500, app(CommissionLedger::class)->balances($usd['account']->id)['earned_delta']);
    }

    public function test_immutable_database_history_rejects_update(): void
    {
        $f = $this->fixture('1000'); $this->receipt($f, '100');
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('commission_ledger_entries')->where('account_id', $f['account']->id)->update(['earned_delta' => 999]);
    }

    public static function receiptPlans(): array
    {
        return ['single' => [['1000'], 5000], '30-40-30' => [['300', '400', '300'], 5000],
            'unequal' => [['1.23', '298.77', '700'], 5000], 'partial installment' => [['123.45'], 617],
            'two receipts one installment' => [['200', '100'], 1500]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('receiptPlans')]
    public function test_receipt_plans(array $amounts, int $expected): void
    {
        $f = $this->fixture('1000');
        foreach ($amounts as $amount) $this->receipt($f, $amount);
        $this->assertSame($expected, app(CommissionLedger::class)->balances($f['account']->id)['earned_delta']);
    }

    public function test_multiple_refunds_reverse_cumulatively_with_exact_final_cent(): void
    {
        $f = $this->fixture('1.00'); $p = $this->receipt($f, '1.00');
        $this->correction($f, 'refund', '0.33', $p);
        $this->correction($f, 'refund', '0.33', $p);
        $this->correction($f, 'refund', '0.34', $p);
        $this->assertSame(0, app(CommissionLedger::class)->balances($f['account']->id)['earned_delta']);
        $this->assertSame(3, DB::table('commission_ledger_entries')->where('kind', 'reversal')->count());
    }

    public function test_sales_cannot_read_another_employee_or_approve_compensation(): void
    {
        $f = $this->fixture('1000'); $this->receipt($f, '100');
        $other = User::factory()->create(['role' => 'sales', 'status' => 'active', 'record_scope' => 'all']);
        $this->actingAs($other)->getJson('/api/commission-ledger')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/commission-ledger/'.$f['account']->id.'/history')->assertNotFound();
        $this->getJson('/api/records/commissions')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->sales)->getJson('/api/commission-ledger')->assertOk()->assertJsonPath('data.0.balances.earned', '5.00')->assertJsonPath('totals_by_currency.EGP.earned', '5.00')->assertJsonPath('totals_by_currency.EGP.potential', '50.00');
        $this->postJson('/api/commission-ledger/requests', ['kind' => 'approve', 'account_id' => $f['account']->id, 'salesperson_id' => $this->sales->id, 'amount' => '5', 'reason' => 'Unauthorized self compensation', 'idempotency_key' => (string) Str::uuid()])->assertForbidden();
    }

    public function test_independent_review_and_command_replay(): void
    {
        $f = $this->fixture('1000'); $this->receipt($f, '100');
        $input = ['kind' => 'approve', 'account_id' => $f['account']->id, 'salesperson_id' => $this->sales->id, 'amount' => '5', 'reason' => 'Synthetic approval idempotency', 'idempotency_key' => (string) Str::uuid()];
        $this->actingAs($this->admin);
        $r = $this->postJson('/api/commission-ledger/requests', $input)->assertCreated()->json('data');
        $this->postJson('/api/commission-ledger/requests', $input)->assertCreated()->assertJsonPath('data.id', $r['id']);
        $this->postJson('/api/commission-ledger/requests/'.$r['id'].'/review', ['decision' => 'approved', 'review_note' => 'Requester cannot self approve'])->assertForbidden();
        $this->actingAs($this->manager);
        $review = ['decision' => 'approved', 'review_note' => 'Independent synthetic reviewed approval'];
        $this->postJson('/api/commission-ledger/requests/'.$r['id'].'/review', $review)->assertOk();
        $this->postJson('/api/commission-ledger/requests/'.$r['id'].'/review', $review)->assertOk();
        $this->assertSame(500, app(CommissionLedger::class)->balances($f['account']->id)['approved_delta']);
    }

    public function test_duplicate_receipt_reference_cannot_create_a_second_receipt(): void
    {
        $f = $this->fixture('1000'); $p = $this->receipt($f, '100');
        $this->actingAs($this->admin)->postJson('/api/records/payments', ['name' => $p->name, 'payment_schedule_id' => $f['schedule']['id'], 'amount' => '100', 'paid_date' => now()->toDateString(), 'method' => 'cash'])->assertUnprocessable();
        $this->assertSame(1, DB::table('payments')->count());
        $this->assertSame(500, app(CommissionLedger::class)->balances($f['account']->id)['earned_delta']);
    }

    public function test_cancellation_requires_refund_and_credit_settlement(): void
    {
        $f = $this->fixture('1000'); $p = $this->receipt($f, '100');
        $this->correction($f, 'refund', '100', $p);
        $this->correction($f, 'credit_note', '1000');
        $this->actingAs($this->admin)->putJson('/api/records/deals/'.$f['deal']['id'], [...$this->dealInput($f['deal']['id']), 'status' => 'cancelled'])->assertOk();
        $b = app(CommissionLedger::class)->balances($f['account']->id);
        $this->assertSame(0, $b['earned_delta']); $this->assertSame(0, $b['potential_delta']);
    }

    public function test_sales_reassignment_keeps_original_approved_attribution(): void
    {
        $f = $this->fixture('1000'); $this->receipt($f, '100');
        $new = User::factory()->create(['role' => 'sales', 'status' => 'active']);
        $this->actingAs($this->admin)->putJson('/api/records/deals/'.$f['deal']['id'], [...$this->dealInput($f['deal']['id']), 'salesperson_id' => $new->id])->assertOk();
        $this->receipt($f, '100');
        $this->assertSame(1000, app(CommissionLedger::class)->balances($f['account']->id, $this->sales->id)['earned_delta']);
        $this->assertSame(0, app(CommissionLedger::class)->balances($f['account']->id, $new->id)['earned_delta']);
    }

    public function test_reviewed_rate_change_versions_only_future_cash(): void
    {
        $f = $this->fixture('1000'); $this->receipt($f, '200');
        $w = app(WorkflowService::class)->request(['kind' => 'commission_rate', 'deal_id' => $f['deal']['id'], 'reason' => 'Synthetic future-only rate policy', 'payload' => ['commission_percentage' => '6']], $this->admin);
        app(WorkflowService::class)->review($w['id'], ['decision' => 'approved', 'review_note' => 'Independent future policy approval'], User::factory()->create(['role'=>'finance','status'=>'active']));
        $this->receipt($f, '800');
        $b = app(CommissionLedger::class)->balances($f['account']->id);
        $this->assertSame(6000, $b['earned_delta']);
        $this->assertSame(2, DB::table('commission_policy_versions')->where('account_id', $f['account']->id)->count());
        $this->assertSame('10.00', DB::table('commission_ledger_entries')->where('kind', 'accrual')->orderBy('id')->value('earned_delta'));
        $history = $this->actingAs($this->admin)->getJson('/api/commission-ledger/'.$f['account']->id.'/history')->assertOk()->json('entries');
        $accruals = collect($history)->where('kind', 'accrual')->values();
        $this->assertSame(['6.00', '5.00'], $accruals->pluck('policy_rate')->all());
        $this->assertSame([$this->sales->id, $this->sales->id], $accruals->pluck('salesperson_id')->all());
    }

    public function test_recovery_cannot_be_repeated_past_the_actual_clawback(): void
    {
        $f = $this->fixture('1000'); $p = $this->receipt($f, '1000');
        $this->command($f, 'approve', '50');
        $this->command($f, 'payout', '50', ['method' => 'cash', 'reference' => 'SYNTHETIC-PAYOUT', 'paid_date' => now()->toDateString()]);
        $this->correction($f, 'refund', '1000', $p);
        $this->command($f, 'recovery', '50', ['method' => 'cash', 'reference' => 'SYNTHETIC-RECOVERY', 'paid_date' => now()->toDateString()]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->command($f, 'recovery', '0.01', ['method' => 'cash', 'reference' => 'SYNTHETIC-DOUBLE', 'paid_date' => now()->toDateString()]);
    }

    public function test_historical_pending_requires_explicit_review_and_never_replays_old_receipts(): void
    {
        config(['commission_ledger.enabled' => false]);
        $f = $this->fixture('1000'); $p = $this->receipt($f, '300');
        config(['commission_ledger.enabled' => true]);
        $ledger = app(CommissionLedger::class);
        $this->assertNull($ledger->account($f['deal']['id']));
        $row = collect(app(\App\Services\CommissionReconciliation::class)->report()['deals'])->firstWhere('deal_id', $f['deal']['id']);
        $c = DB::table('commissions')->where('deal_id', $f['deal']['id'])->first();
        $r = app(CommissionOperations::class)->request(['kind' => 'historical_baseline', 'commission_id' => $c->id, 'salesperson_id' => $this->sales->id,
            'snapshot_sha256' => $row['snapshot_sha256'], 'baseline_lots' => [['payment_id' => $p->id, 'earned' => '15', 'approved' => '0', 'paid' => '0', 'recovered' => '0']],
            'reason' => 'Explicit synthetic historical baseline review', 'idempotency_key' => (string) Str::uuid()], $this->admin);
        app(CommissionOperations::class)->review($r['id'], ['decision' => 'approved', 'review_note' => 'Verified original sources and opening balances'], $this->manager);
        $account = $ledger->account($f['deal']['id']);
        $ledger->receipt($p, $this->admin->id);
        $this->assertSame(1500, $ledger->balances($account->id)['earned_delta']);
        $this->assertSame(0, $ledger->balances($account->id)['cash_paid_delta']);
        $this->correction($f, 'refund', '80', $p);
        $this->assertSame(1100, $ledger->balances($account->id)['earned_delta']);
        $this->assertSame('pending', DB::table('commissions')->find($c->id)->status);
        $this->assertSame('50.00', DB::table('commissions')->find($c->id)->amount);
    }

    public function test_pending_before_baseline_refund_approved_afterwards_is_not_skipped_by_request_id(): void
    {
        config(['commission_ledger.enabled' => false]);
        $f = $this->fixture('1000'); $p = $this->receipt($f, '300');
        $workflow = app(WorkflowService::class);
        $pending = $workflow->request(['kind' => 'refund', 'deal_id' => $f['deal']['id'], 'payment_id' => $p->id,
            'amount' => '80', 'reason' => 'Synthetic refund pending before opening review'], $this->admin);
        $prior = $this->correction($f, 'credit_note', '10');
        $this->assertGreaterThan($pending['id'], $prior->id);
        config(['commission_ledger.enabled' => true]);
        $row = collect(app(\App\Services\CommissionReconciliation::class)->report()['deals'])->firstWhere('deal_id', $f['deal']['id']);
        $c = DB::table('commissions')->where('deal_id', $f['deal']['id'])->first();
        $request = app(CommissionOperations::class)->request(['kind' => 'historical_baseline', 'commission_id' => $c->id,
            'salesperson_id' => $this->sales->id, 'snapshot_sha256' => $row['snapshot_sha256'],
            'baseline_lots' => [['payment_id' => $p->id, 'earned' => '15', 'approved' => '0', 'paid' => '0', 'recovered' => '0']],
            'reason' => 'Synthetic opening excludes still pending refund', 'idempotency_key' => (string) Str::uuid()], $this->admin);
        app(CommissionOperations::class)->review($request['id'], ['decision' => 'approved', 'review_note' => 'Independent opening source membership verified'], $this->manager);
        $ledger = app(CommissionLedger::class); $account = $ledger->account($f['deal']['id']);
        $this->assertSame($account->id, DB::table('commission_actions')->find($request['id'])->account_id);
        $ledger->adjustment($prior, $this->manager->id);
        $this->assertSame(1500, $ledger->balances($account->id)['earned_delta']);
        $workflow->review($pending['id'], ['decision' => 'approved', 'review_note' => 'Approve pending refund after opening baseline'], $this->manager);
        $ledger->adjustment(DB::table('workflow_requests')->find($pending['id']), $this->manager->id);
        $this->assertSame(1100, $ledger->balances($account->id)['earned_delta']);
        $this->assertSame(1, DB::table('commission_ledger_entries')->where('kind', 'reversal')->count());
    }

    public function test_future_offset_is_explicit_reviewed_and_not_a_cash_or_salary_deduction(): void
    {
        $old = $this->fixture('1000'); $p = $this->receipt($old, '1000');
        $this->command($old, 'approve', '50');
        $this->command($old, 'payout', '50', ['method' => 'cash', 'reference' => 'SYNTHETIC-OLD', 'paid_date' => now()->toDateString()]);
        $this->correction($old, 'refund', '200', $p);
        $next = $this->fixture('1000'); $this->receipt($next, '1000'); $this->command($next, 'approve', '50');
        $this->command($old, 'offset', '10', ['target_account_id' => $next['account']->id]);
        $ledger = app(CommissionLedger::class);
        $this->assertSame(0, array_sum(array_column($ledger->lots($old['account']->id), 'clawback')));
        $this->assertSame(4000, array_sum(array_column($ledger->lots($next['account']->id), 'payable')));
        $this->assertSame(0, $ledger->balances($next['account']->id)['cash_paid_delta']);
        $this->assertSame(1000, $ledger->balances($next['account']->id)['offset_paid_delta']);
    }

    public function test_policy_inactive_never_backfills_collected_receipts(): void
    {
        config(['commission_ledger.new_deals_enabled' => false]);
        $f = $this->fixture('1000'); $this->receipt($f, '100');
        $this->assertSame(0, app(CommissionLedger::class)->balances($f['account']->id)['earned_delta']);
        config(['commission_ledger.new_deals_enabled' => true]);
        $r = app(CommissionOperations::class)->request(['kind' => 'activate', 'account_id' => $f['account']->id, 'salesperson_id' => $this->sales->id,
            'reason' => 'Do not activate already collected funds blindly', 'idempotency_key' => (string) Str::uuid()], $this->admin);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(CommissionOperations::class)->review($r['id'], ['decision' => 'approved', 'review_note' => 'Must reject without explicit historical baseline'], $this->manager);
    }

    public function test_unpaid_cancellation_earns_nothing_and_populated_rollback_refuses(): void
    {
        $f = $this->fixture('1000');
        $this->actingAs($this->admin)->putJson('/api/records/deals/'.$f['deal']['id'], [...$this->dealInput($f['deal']['id']), 'status' => 'cancelled'])->assertOk();
        $b = app(CommissionLedger::class)->balances($f['account']->id);
        $this->assertSame(0, $b['potential_delta']); $this->assertSame(0, $b['earned_delta']);
        $migration = require database_path('migrations/2026_12_05_000001_create_cash_commission_ledger.php');
        try { $migration->down(); $this->fail('Populated history must never be removed by rollback.'); }
        catch (\RuntimeException $e) { $this->assertStringContainsString('Preserve populated commission history', $e->getMessage()); }
        $this->assertDatabaseCount('commission_accounts', 1);
    }

    public function test_exhibition_permission_blocks_even_own_compensation_from_other_events(): void
    {
        $f = $this->fixture('1000'); $this->receipt($f, '100');
        DB::table('users')->where('id', $this->sales->id)->update(['authorization_scoped' => true, 'all_exhibitions' => false]);
        $this->sales->refresh();
        $this->actingAs($this->sales)->getJson('/api/commission-ledger')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/commission-ledger/'.$f['account']->id.'/history')->assertNotFound();
    }

    public function test_paid_historical_baseline_preserves_paid_history_and_refund_fences(): void
    {
        config(['commission_ledger.enabled' => false]);
        $f = $this->fixture('1000'); $p = $this->receipt($f, '1000');
        $c = DB::table('commissions')->where('deal_id', $f['deal']['id'])->first();
        $input = ['name' => $c->name, 'deal_id' => $c->deal_id, 'salesperson_id' => $c->salesperson_id, 'amount' => $c->amount];
        app(CrmService::class)->save('commissions', [...$input, 'status' => 'approved'], $this->admin, $c->id);
        app(CrmService::class)->save('commissions', [...$input, 'status' => 'paid'], $this->admin, $c->id);
        $this->correction($f, 'refund', '200', $p);
        config(['commission_ledger.enabled' => true]);
        $row = collect(app(\App\Services\CommissionReconciliation::class)->report()['deals'])->firstWhere('deal_id', $f['deal']['id']);
        $r = app(CommissionOperations::class)->request(['kind' => 'historical_baseline', 'commission_id' => $c->id, 'salesperson_id' => $this->sales->id,
            'snapshot_sha256' => $row['snapshot_sha256'], 'baseline_lots' => [['payment_id' => $p->id, 'earned' => '40', 'approved' => '40', 'paid' => '50', 'recovered' => '0']],
            'reason' => 'Review synthetic old paid amount and prior refund', 'idempotency_key' => (string) Str::uuid()], $this->admin);
        app(CommissionOperations::class)->review($r['id'], ['decision' => 'approved', 'review_note' => 'Verified historical cash payment and earlier refund'], $this->manager);
        $a = app(CommissionLedger::class)->account($f['deal']['id']);
        $this->assertSame(1000, array_sum(array_column(app(CommissionLedger::class)->lots($a->id), 'clawback')));
        $this->correction($f, 'receipt_reversal', '800', $p);
        $b = app(CommissionLedger::class)->balances($a->id);
        $this->assertSame(0, $b['earned_delta']); $this->assertSame(5000, $b['cash_paid_delta']);
        $this->assertSame('paid', DB::table('commissions')->find($c->id)->status);
        $this->assertSame(1, DB::table('payments')->count());
    }

    public function test_historical_paid_entitlement_after_unpaid_credit_does_not_manufacture_clawback(): void
    {
        config(['commission_ledger.enabled' => false]);
        $f = $this->fixture('1000'); $this->correction($f, 'credit_note', '200'); $p = $this->receipt($f, '800');
        $c = DB::table('commissions')->where('deal_id', $f['deal']['id'])->first();
        $input = ['name' => $c->name, 'deal_id' => $c->deal_id, 'salesperson_id' => $c->salesperson_id, 'amount' => $c->amount];
        app(CrmService::class)->save('commissions', [...$input, 'status' => 'approved'], $this->admin, $c->id);
        app(CrmService::class)->save('commissions', [...$input, 'status' => 'paid'], $this->admin, $c->id);
        config(['commission_ledger.enabled' => true]);
        $row = collect(app(\App\Services\CommissionReconciliation::class)->report()['deals'])->firstWhere('deal_id', $f['deal']['id']);
        $r = app(CommissionOperations::class)->request(['kind' => 'historical_baseline', 'commission_id' => $c->id, 'salesperson_id' => $this->sales->id,
            'snapshot_sha256' => $row['snapshot_sha256'], 'baseline_lots' => [['payment_id' => $p->id, 'earned' => '50', 'approved' => '50', 'paid' => '50', 'recovered' => '0']],
            'reason' => 'Preserve actual legacy entitlement after unpaid credit', 'idempotency_key' => (string) Str::uuid()], $this->admin);
        app(CommissionOperations::class)->review($r['id'], ['decision' => 'approved', 'review_note' => 'Credit is not a cash refund or retroactive reduction'], $this->manager);
        $a = app(CommissionLedger::class)->account($f['deal']['id']);
        $this->assertSame(5000, app(CommissionLedger::class)->balances($a->id)['earned_delta']);
        $this->assertSame(0, array_sum(array_column(app(CommissionLedger::class)->lots($a->id), 'clawback')));
    }

    public function test_numeric_string_future_recipient_cannot_approve_their_own_attribution(): void
    {
        $f = $this->fixture('1000'); $this->receipt($f, '100');
        $r = $this->actingAs($this->admin)->postJson('/api/commission-ledger/requests', ['kind' => 'attribution', 'account_id' => (string) $f['account']->id,
            'salesperson_id' => (string) $this->sales->id, 'new_salesperson_id' => (string) $this->manager->id,
            'reason' => 'Synthetic numeric string review boundary', 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('data');
        $this->actingAs($this->manager)->postJson('/api/commission-ledger/requests/'.$r['id'].'/review',
            ['decision' => 'approved', 'review_note' => 'Must reject the future recipient as reviewer'])->assertForbidden();
        $this->assertSame($this->sales->id, app(CommissionLedger::class)->version($f['account'])->salesperson_id);
    }

    public function test_disabling_the_ledger_freezes_enrolled_financial_writes_instead_of_omitting_events(): void
    {
        $f = $this->fixture('1000'); $p = $this->receipt($f, '100');
        $w = app(WorkflowService::class)->request(['kind' => 'refund', 'deal_id' => $f['deal']['id'], 'payment_id' => $p->id, 'amount' => '100', 'reason' => 'Synthetic pending refund before dependency disabled'], $this->admin);
        config(['commission_ledger.enabled' => false]);
        $this->actingAs($this->admin)->postJson('/api/records/payments', ['name' => 'MUST-NOT-POST', 'payment_schedule_id' => $f['schedule']['id'], 'amount' => '100', 'paid_date' => now()->toDateString(), 'method' => 'cash'])->assertStatus(503);
        $this->actingAs($this->manager)->postJson('/api/workspace/requests/'.$w['id'].'/review', ['decision' => 'approved', 'review_note' => 'Must fail closed while ledger disabled'])->assertStatus(503);
        $this->assertSame(1, DB::table('payments')->count());
        $this->assertSame('pending', DB::table('workflow_requests')->find($w['id'])->status);
    }

    public function test_deal_projection_uses_the_authoritative_ceiling_and_original_compensation_owner(): void
    {
        $f = $this->fixture('1026', ['base_price' => '1000', 'discount_percentage' => '10', 'tax_percentage' => '14']);
        DB::table('deals')->where('id', $f['deal']['id'])->update(['attributes' => json_encode(['commission_potential' => '9999.00'])]);
        $this->actingAs($this->admin)->getJson('/api/metadata')->assertOk()->assertJsonPath('features.cash_commissions', true);
        $this->actingAs($this->admin)->getJson('/api/records/deals/'.$f['deal']['id'])->assertOk()->assertJsonPath('data.commission_potential', '45.00');
        $next = User::factory()->create(['role' => 'sales', 'status' => 'active', 'record_scope' => 'all']);
        app(CrmService::class)->save('deals', [...$this->dealInput($f['deal']['id']), 'salesperson_id' => $next->id], $this->admin, $f['deal']['id']);
        $this->actingAs($next)->getJson('/api/records/deals/'.$f['deal']['id'])->assertOk()->assertJsonMissingPath('data.commission_potential')->assertJsonMissingPath('data.commission_percentage');
        $this->actingAs($this->sales)->getJson('/api/records/deals/'.$f['deal']['id'])->assertOk()->assertJsonPath('data.commission_potential', '45.00');
        config(['commission_ledger.enabled' => false]);
        $this->actingAs($this->admin)->getJson('/api/metadata')->assertOk()->assertJsonPath('features.cash_commissions', false);
    }

    public function test_reviewed_future_attribution_preserves_old_lots_and_employee_statement_totals(): void
    {
        $f = $this->fixture('1000'); $this->receipt($f, '100');
        $next = User::factory()->create(['role' => 'sales', 'status' => 'active', 'record_scope' => 'all']);
        $r = app(CommissionOperations::class)->request(['kind' => 'attribution', 'account_id' => $f['account']->id, 'salesperson_id' => $this->sales->id,
            'new_salesperson_id' => $next->id, 'reason' => 'Synthetic independently reviewed future attribution', 'idempotency_key' => (string) Str::uuid()], $this->admin);
        app(CommissionOperations::class)->review($r['id'], ['decision' => 'approved', 'review_note' => 'Past lots remain with original approved employee'], $this->manager);
        $this->receipt($f, '900');
        $ledger = app(CommissionLedger::class);
        $this->assertSame(500, $ledger->balances($f['account']->id, $this->sales->id)['earned_delta']);
        $this->assertSame(4500, $ledger->balances($f['account']->id, $next->id)['earned_delta']);
        $this->actingAs($this->sales)->getJson('/api/commission-ledger')->assertOk()->assertJsonPath('totals_by_currency.EGP.potential', '5.00');
        $this->actingAs($next)->getJson('/api/commission-ledger')->assertOk()->assertJsonPath('totals_by_currency.EGP.potential', '45.00');
        $this->getJson('/api/records/deals/'.$f['deal']['id'])->assertOk()->assertJsonPath('data.commission_potential', '45.00');
        $this->actingAs($this->admin)->getJson('/api/records/deals/'.$f['deal']['id'])->assertOk()->assertJsonPath('data.commission_potential', '50.00');
    }
}
