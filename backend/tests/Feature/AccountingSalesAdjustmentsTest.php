<?php
namespace Tests\Feature;

use App\Services\{AccountingLedger, AccountingSalesPosting, AccountingSalesAdjustments, CommissionLedger, WorkflowService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SalesLedgerFixture;
use Tests\TestCase;

class AccountingSalesAdjustmentsTest extends TestCase
{
    use RefreshDatabase;
    private SalesLedgerFixture $f;
    protected function setUp(): void { parent::setUp(); $this->f = new SalesLedgerFixture; config(['accounting.sales_adjustments_enabled' => true]); }
    private function source(string $kind, int $en, array $values, bool $post = true): array
    {
        $f = $this->f; $s = app(AccountingSalesPosting::class);
        $id = $s->prepare($f->entity, $kind, $f->common($en) + $values, $f->maker);
        $j = $s->approve($f->entity, $kind, $id, $f->reviewer); if ($post) { $f->post($j); } return [$id, $j];
    }
    private function balance(string $code): string
    {
        $f = $this->f; return collect(app(AccountingLedger::class)->trialBalance($f->entity, $f->maker)['data'])->keyBy('code')[$code]->balance ?? '0.00';
    }
    private function profile(int $en): object
    {
        $f = $this->f; config(['commission_ledger.enabled' => true]); $s = app(AccountingSalesPosting::class);
        $id = $s->prepare($f->entity, 'commission_profiles', ['command_key' => (string) Str::uuid(), 'enrollment_id' => $en,
            'reason' => 'Synthetic finance owner reviewed five percent source policy', 'cost_treatment' => 'expense', 'cost_account_id' => $f->accounts['5310'],
            'payable_account_id' => $f->accounts['2410'], 'recovery_account_id' => $f->accounts['1310']], $f->maker);
        $s->approve($f->entity, 'commission_profiles', $id, $f->reviewer); return app(CommissionLedger::class)->account($f->deal);
    }
    private function action(object $a, string $kind, string $amount): void
    {
        $f = $this->f; $ops = app(\App\Services\CommissionOperations::class);
        $data = ['kind' => $kind, 'account_id' => $a->id, 'salesperson_id' => $f->maker->id, 'amount' => $amount,
            'idempotency_key' => (string) Str::uuid(), 'reason' => 'Synthetic independently reviewed commission '.$kind];
        if ($kind !== 'approve') { $data += ['method' => 'bank_transfer', 'reference' => 'SYNTH-'.Str::uuid(), 'paid_date' => '2026-12-08']; }
        $r = $ops->request($data, $f->maker); $ops->review($r['id'], ['decision' => 'approved', 'review_note' => 'Synthetic checked original cash evidence'], $f->reviewer);
    }
    public function test_credit_refund_approval_and_executed_refund_are_separate_replay_safe_events(): void
    {
        $f = $this->f; $en = $f->enroll(); [$invoice] = $f->invoice($en); [$clearing] = $f->clearing($en, $f->payment('10260'));
        $this->source('allocations', $en, ['invoice_id' => $invoice, 'clearing_id' => $clearing, 'amount' => '10260']);
        $before = hash('sha256', DB::table('payments')->get()->toJson());
        [$credit] = $this->source('credit_notes', $en, ['invoice_id' => $invoice, 'amount' => '2280']);
        $c = DB::table('accounting_sales_credit_notes')->find($credit);
        $this->assertSame(200000, $c->net_minor); $this->assertSame(28000, $c->vat_minor); $this->assertSame(228000, $c->to_advance_minor);
        $this->assertSame('10260.00', $this->balance('1010'));
        [$auth] = $this->source('refund_authorizations', $en, ['clearing_id' => $clearing, 'amount' => '2280', 'refund_account_id' => $f->accounts['2310']]);
        $this->assertSame('10260.00', $this->balance('1010')); $this->assertSame('-2280.00', $this->balance('2310'));
        [$refund, $j] = $this->source('refunds', $en, ['authorization_id' => $auth, 'amount' => '2280', 'executed_on' => '2026-12-08', 'execution_reference' => 'SYNTH-REFUND-'.Str::uuid(), 'evidence_reference' => 'Synthetic actual bank execution evidence']);
        app(AccountingLedger::class)->transition($f->entity, $j, 'post', $f->maker);
        $this->assertSame('7980.00', $this->balance('1010')); $this->assertSame('0.00', $this->balance('2310'));
        $this->assertSame(1, DB::table('accounting_sales_refunds')->count());
        $this->assertSame($before, hash('sha256', DB::table('payments')->get()->toJson()));
        $w = app(WorkflowService::class); $this->assertSame(228000, $w->credit($f->deal)); $this->assertSame(798000, $w->received($f->deal));
        $this->assertSame(798000, $w->scheduleReceived($f->schedule)); $this->assertSame(228000, $w->scheduleCredit($f->schedule));
        \App\Services\FinancialSnapshot::prime([$f->deal]); DB::enableQueryLog(); DB::flushQueryLog();
        \App\Services\FinancialSnapshot::readProjection(function () use ($w, $f) {
            $this->assertSame(228000, $w->credit($f->deal)); $this->assertSame(798000, $w->received($f->deal));
            $this->assertSame(228000, $w->scheduleCredit($f->schedule)); $this->assertSame(798000, $w->scheduleReceived($f->schedule));
        });
        $queries = count(DB::getQueryLog()); DB::disableQueryLog(); $this->assertSame(0, $queries, 'Primed source serialization must not issue queries per deal/schedule.');
        $this->assertFalse(\App\Services\FinancialSnapshot::reading());
        $overview = app(AccountingSalesPosting::class)->overview($f->entity, $f->deal, $f->maker);
        $this->assertSame(0, $overview['invoices'][0]->remaining_minor); $this->assertSame(0, $overview['clearings'][0]->remaining_minor);
    }

    public function test_original_commission_lot_is_earned_on_clearing_and_reversed_only_on_executed_refund(): void
    {
        $f = $this->f; $en = $f->enroll(); config(['commission_ledger.enabled' => true]);
        $s = app(AccountingSalesPosting::class);
        $profile = $s->prepare($f->entity, 'commission_profiles', ['command_key' => (string) Str::uuid(), 'enrollment_id' => $en,
            'reason' => 'Synthetic reviewed original five percent commission GL mapping', 'cost_treatment' => 'expense', 'cost_account_id' => $f->accounts['5310'],
            'payable_account_id' => $f->accounts['2410'], 'recovery_account_id' => $f->accounts['1310']], $f->maker);
        $s->approve($f->entity, 'commission_profiles', $profile, $f->reviewer);
        [$invoice] = $f->invoice($en); $p = $f->payment('10260');
        $l = app(CommissionLedger::class); $a = $l->account($f->deal);
        $this->assertSame(0, $l->balances($a->id)['earned_delta']);
        [$clearing] = $f->clearing($en, $p);
        $this->assertSame(45000, $l->balances($a->id)['earned_delta']);
        $effect = DB::table('accounting_commission_effects')->first();
        $this->source('commission_posts', $en, ['effect_id' => $effect->id]);
        $this->assertSame('450.00', $this->balance('5310')); $this->assertSame('-450.00', $this->balance('2410'));
        $this->source('allocations', $en, ['invoice_id' => $invoice, 'clearing_id' => $clearing, 'amount' => '10260']);
        $this->source('credit_notes', $en, ['invoice_id' => $invoice, 'amount' => '2280']);
        $this->assertSame(45000, $l->balances($a->id)['earned_delta']);
        [$auth] = $this->source('refund_authorizations', $en, ['clearing_id' => $clearing, 'amount' => '2280', 'refund_account_id' => $f->accounts['2310']]);
        $this->assertSame(45000, $l->balances($a->id)['earned_delta']);
        $this->source('refunds', $en, ['authorization_id' => $auth, 'amount' => '2280', 'executed_on' => '2026-12-08', 'execution_reference' => 'SYNTH-'.Str::uuid(), 'evidence_reference' => 'Synthetic actual refund evidence']);
        $this->assertSame(35000, $l->balances($a->id)['earned_delta']);
        $reversal = DB::table('accounting_commission_effects')->orderByDesc('id')->first(); $this->source('commission_posts', $en, ['effect_id' => $reversal->id]);
        $this->assertSame('350.00', $this->balance('5310')); $this->assertSame('-350.00', $this->balance('2410'));
        $this->assertSame(2, DB::table('accounting_employee_entries')->where('account_id', $f->accounts['2410'])->count());
    }

    public function test_paid_commission_refund_creates_recovery_and_recovered_cash_has_no_second_expense(): void
    {
        $f = $this->f; $en = $f->enroll(); $a = $this->profile($en); config(['commission_ledger.payouts_enabled' => true]);
        [$invoice] = $f->invoice($en); [$clearing] = $f->clearing($en, $f->payment('10260'));
        $this->action($a, 'approve', '450'); $this->action($a, 'payout', '450');
        $this->source('allocations', $en, ['invoice_id' => $invoice, 'clearing_id' => $clearing, 'amount' => '10260']);
        $this->source('credit_notes', $en, ['invoice_id' => $invoice, 'amount' => '2280']);
        [$auth] = $this->source('refund_authorizations', $en, ['clearing_id' => $clearing, 'amount' => '2280', 'refund_account_id' => $f->accounts['2310']]);
        $this->source('refunds', $en, ['authorization_id' => $auth, 'amount' => '2280', 'executed_on' => '2026-12-08', 'execution_reference' => 'SYNTH-'.Str::uuid(), 'evidence_reference' => 'Synthetic actual execution evidence']);
        $lot = array_values(app(CommissionLedger::class)->lots($a->id))[0]; $this->assertSame(10000, $lot['clawback']);
        $this->action($a, 'recovery', '100');
        foreach (DB::table('accounting_commission_effects')->orderBy('id')->get() as $effect) { $this->source('commission_posts', $en, ['effect_id' => $effect->id]); }
        $this->assertSame('350.00', $this->balance('5310')); $this->assertSame('0.00', $this->balance('2410')); $this->assertSame('0.00', $this->balance('1310'));
        $this->assertSame('7630.00', $this->balance('1010'));
        $b = app(CommissionLedger::class)->balances($a->id); $this->assertSame(35000, $b['earned_delta']); $this->assertSame(35000, $b['potential_delta']);
        $this->assertSame(4, DB::table('accounting_commission_effects')->count());
    }

    public function test_caps_independent_review_disabled_dependencies_and_private_source_contracts(): void
    {
        $f = $this->f; $en = $f->enroll(); [$invoice] = $f->invoice($en); [$clearing] = $f->clearing($en);
        $url = '/api/accounting/'.$f->entity.'/sales-sources/';
        $draft = $this->actingAs($f->maker)->postJson($url.'credit_notes', $f->common($en) + ['invoice_id' => $invoice, 'amount' => '100.00'])->assertCreated()->json('id');
        $this->postJson($url.'credit_notes/'.$draft.'/approve')->assertUnprocessable();
        $this->postJson($url.'credit_notes', $f->common($en) + ['invoice_id' => $invoice, 'amount' => '10260.01'])->assertUnprocessable();
        $this->postJson($url.'refund_authorizations', $f->common($en) + ['clearing_id' => $clearing, 'amount' => '5130.01', 'refund_account_id' => $f->accounts['2310']])->assertUnprocessable();
        [$auth] = $this->source('refund_authorizations', $en, ['clearing_id' => $clearing, 'amount' => '5130', 'refund_account_id' => $f->accounts['2310']]);
        $this->postJson($url.'refunds', $f->common($en) + ['authorization_id' => $auth, 'amount' => '5130.01', 'executed_on' => '2026-12-08', 'execution_reference' => 'SYNTH-TOO-LARGE', 'evidence_reference' => 'Synthetic actual execution evidence'])->assertUnprocessable();
        $this->postJson($url.'refunds', $f->common($en) + ['authorization_id' => $auth, 'amount' => '1', 'executed_on' => '2027-01-01', 'execution_reference' => 'SYNTH-FUTURE', 'evidence_reference' => 'Synthetic future execution evidence'])->assertUnprocessable();
        $this->postJson($url.'credit_notes', $f->common($en) + ['invoice_id' => $invoice, 'amount' => '1', 'journal_id' => 999])->assertUnprocessable();
        [$id, $j] = $this->source('refunds', $en, ['authorization_id' => $auth, 'amount' => '10', 'executed_on' => '2026-12-08', 'execution_reference' => 'SYNTH-DISABLED-POST', 'evidence_reference' => 'Synthetic bank reference evidence'], false);
        config(['accounting.sales_adjustments_enabled' => false]);
        $this->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/submit')->assertStatus(503);
        $this->getJson('/api/accounting/'.$f->entity.'/sales-ledger/'.$f->deal)->assertOk()->assertJsonPath('adjustments_enabled', false)->assertJsonCount(1, 'refunds');
        $this->assertSame('5130.00', $this->balance('1010'));
    }

    public function test_unpaid_credit_reduces_ar_and_original_tax_without_returning_cash(): void
    {
        $f = $this->f; $en = $f->enroll(); [$invoice] = $f->invoice($en);
        [$id] = $this->source('credit_notes', $en, ['invoice_id' => $invoice, 'amount' => '2280']);
        $r = DB::table('accounting_sales_credit_notes')->find($id); $this->assertSame(228000, $r->to_ar_minor); $this->assertSame(0, $r->to_advance_minor);
        $this->assertSame('7980.00', $this->balance('1100')); $this->assertSame('-7000.00', $this->balance('2300')); $this->assertSame('-980.00', $this->balance('2500'));
        $this->assertSame('0.00', $this->balance('1010')); $this->assertSame(0, DB::table('accounting_credit_releases')->count());
    }

    public function test_pending_receipt_is_not_a_commission_opening_and_dependencies_fail_closed(): void
    {
        $f = $this->f; $en = $f->enroll(); $p = $f->payment('5130'); $a = $this->profile($en); $f->invoice($en);
        $this->assertSame(0, app(CommissionLedger::class)->balances($a->id)['earned_delta']);
        $s = app(AccountingSalesPosting::class);
        $id = $s->prepare($f->entity, 'clearings', $f->common($en) + ['payment_id' => $p, 'cleared_on' => '2026-12-08', 'clearing_reference' => 'SYNTH-DEPENDENCY-CHECK', 'evidence_reference' => 'Synthetic manually checked settlement evidence'], $f->maker);
        $j = $s->approve($f->entity, 'clearings', $id, $f->reviewer);
        $l = app(AccountingLedger::class); $l->transition($f->entity, $j, 'submit', $f->maker); $l->transition($f->entity, $j, 'approve', $f->reviewer);
        config(['commission_ledger.enabled' => false]);
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/post')->assertStatus(503);
        $this->assertSame(0, DB::table('accounting_outbox')->where('journal_id', $j)->count());
        $this->assertSame(0, DB::table('accounting_customer_entries')->where('journal_id', $j)->count());
        $this->assertSame('approved', DB::table('accounting_journals')->find($j)->status);
        $this->assertSame('0.00', $this->balance('1010'));
        config(['commission_ledger.enabled' => true]); $l->transition($f->entity, $j, 'post', $f->maker);
        $this->assertSame(22500, app(CommissionLedger::class)->balances($a->id)['earned_delta']);
        $this->assertSame('5130.00', $this->balance('1010'));
    }

    public function test_compensation_permissions_entity_exhibition_and_record_scope_protect_new_sources(): void
    {
        $f = $this->f; $en = $f->enroll(); $this->profile($en); $f->invoice($en); $f->clearing($en);
        $u = \App\Models\User::factory()->create(['role' => 'finance', 'status' => 'active', 'record_scope' => 'all', 'all_exhibitions' => false, 'authorization_scoped' => true]);
        $l = app(AccountingLedger::class); $l->membership($f->entity, ['user_id' => $u->id, 'access' => true, 'reason' => 'Synthetic restricted source review'], $f->maker);
        $event = DB::table('deals')->where('id', $f->deal)->value('exhibition_id');
        DB::table('exhibition_user')->insert(['user_id' => $u->id, 'exhibition_id' => $event, 'granted_by' => $f->maker->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_permission_overrides')->insert(['user_id' => $u->id, 'permission' => 'commissions.view', 'allowed' => false, 'granted_by' => $f->maker->id, 'created_at' => now(), 'updated_at' => now()]);
        $u->forceFill(['auth_version' => $u->auth_version + 1])->save();
        $url = '/api/accounting/'.$f->entity;
        $this->actingAs($u)->getJson($url.'/sales-ledger/'.$f->deal)->assertOk()->assertJsonCount(0, 'commission_profiles')->assertJsonCount(0, 'commission_effects');
        $this->postJson($url.'/sales-sources/commission_posts', $f->common($en) + ['effect_id' => DB::table('accounting_commission_effects')->value('id')])->assertForbidden();
        $u->forceFill(['record_scope' => 'own', 'auth_version' => $u->auth_version + 1])->save();
        $this->actingAs($u->fresh())->postJson($url.'/sales-sources/credit_notes', $f->common($en) + ['invoice_id' => DB::table('accounting_sales_invoices')->value('id'), 'amount' => '1'])->assertNotFound();
        $other = $l->createEntity(['code' => 'SYNTH_OTHER', 'name' => 'Synthetic other entity', 'finance_owner_id' => $f->reviewer->id], $f->maker);
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$other.'/sales-sources/credit_notes', $f->common($en) + ['invoice_id' => DB::table('accounting_sales_invoices')->value('id'), 'amount' => '1'])->assertNotFound();
        DB::table('exhibition_user')->where('user_id', $u->id)->delete();
        $u->forceFill(['record_scope' => 'all', 'auth_version' => $u->auth_version + 1])->save();
        $this->actingAs($u->fresh())->getJson($url.'/sales-ledger/'.$f->deal)->assertNotFound();
    }

    public function test_credit_rounding_absorbs_original_tax_exactly_and_reviewed_history_refuses_mutation_or_downgrade(): void
    {
        $f = $this->f; $en = $f->enroll(); [$invoice] = $f->invoice($en);
        foreach (['0.01', '0.01', '10259.98'] as $amount) { $this->source('credit_notes', $en, ['invoice_id' => $invoice, 'amount' => $amount]); }
        $this->assertSame(900000, (int) DB::table('accounting_sales_credit_notes')->sum('net_minor'));
        $this->assertSame(126000, (int) DB::table('accounting_sales_credit_notes')->sum('vat_minor'));
        foreach (['1100', '2300', '2500'] as $code) { $this->assertSame('0.00', $this->balance($code)); }
        try { DB::table('accounting_sales_credit_notes')->update(['gross_minor' => 1]); $this->fail('Issued credit rewritten'); }
        catch (\Illuminate\Database\QueryException $e) { $this->assertStringContainsString('immutable', $e->getMessage()); }
        $migration = require database_path('migrations/2026_12_08_000002_sales_adjustments_commission_gl.php');
        try { $migration->down(); $this->fail('Populated history removed'); }
        catch (\RuntimeException $e) { $this->assertStringContainsString('history', $e->getMessage()); }
        $this->assertSame(3, DB::table('accounting_sales_credit_notes')->count());
    }

    public function test_commission_cost_policy_and_fixed_attribution_cannot_be_bypassed(): void
    {
        $f = $this->f; $en = $f->enroll(); config(['commission_ledger.enabled' => true]);
        $url = '/api/accounting/'.$f->entity.'/sales-sources/commission_profiles';
        $this->actingAs($f->maker)->postJson($url, ['command_key' => (string) Str::uuid(), 'enrollment_id' => $en,
            'reason' => 'Synthetic incompatible deferred cost mapping', 'cost_treatment' => 'deferred_cost', 'cost_account_id' => $f->accounts['1800'],
            'payable_account_id' => $f->accounts['2410'], 'recovery_account_id' => $f->accounts['1310']])->assertUnprocessable();
        $a = $this->profile($en);
        $this->putJson('/api/records/deals/'.$f->deal, ['commission_percentage' => '6'])->assertUnprocessable();
        $this->putJson('/api/records/deals/'.$f->deal, ['commission_percentage' => null])->assertUnprocessable();
        try { DB::transaction(fn () => app(CommissionLedger::class)->createVersion($a, DB::table('deals')->find($f->deal), $f->maker->id, 'Synthetic forbidden rate change')); $this->fail('Source rate revised without amendment'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) { $this->assertSame(422, $e->getStatusCode()); }
        $this->assertSame(1, DB::table('commission_policy_versions')->where('account_id', $a->id)->count());
    }

    public function test_issued_unposted_credit_reserves_reduced_contract_capacity_before_another_clearing(): void
    {
        $f = $this->f; $en = $f->enroll(); [$invoice] = $f->invoice($en); $f->clearing($en);
        $this->source('credit_notes', $en, ['invoice_id' => $invoice, 'amount' => '5000'], false);
        $payment = $f->payment('1000');
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/sales-sources/clearings', $f->common($en) + ['payment_id' => $payment,
            'cleared_on' => '2026-12-08', 'clearing_reference' => 'SYNTH-OVER-RESERVED-CONTRACT', 'evidence_reference' => 'Synthetic pending credit reservation check'])->assertUnprocessable();
        $this->assertSame('5130.00', $this->balance('1010')); $this->assertSame(1, DB::table('accounting_sales_clearings')->count());
    }
}
