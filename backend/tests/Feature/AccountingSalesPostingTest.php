<?php

namespace Tests\Feature;

use App\Services\{AccountingLedger, AccountingSalesPosting, CrmService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SalesLedgerFixture;
use Tests\TestCase;

class AccountingSalesPostingTest extends TestCase
{
    use RefreshDatabase;
    private SalesLedgerFixture $f;
    protected function setUp(): void { parent::setUp(); $this->f = new SalesLedgerFixture; }
    private function url(string $kind): string { return '/api/accounting/'.$this->f->entity.'/sales-sources/'.$kind; }
    private function hashes(): array
    {
        $out = []; foreach (['clients', 'deals', 'booths', 'invoices', 'payments', 'payment_schedules', 'commissions', 'commission_ledger_entries', 'workflow_requests'] as $table) {
            $out[$table] = hash('sha256', DB::table($table)->orderBy('id')->get()->toJson());
        } return $out;
    }

    public function test_fixture_refuses_an_untrusted_connection_before_creating_any_records(): void
    {
        $before = $this->hashes(); $count = DB::table('users')->count();
        $old = config('database.connections.mysql.url');
        try {
            config(['database.connections.mysql.url' => 'untrusted-not-a-connection']);
            try { new SalesLedgerFixture; $this->fail('Unsafe fixture admitted'); }
            catch (\RuntimeException $e) { $this->assertStringContainsString('isolated testing connection', $e->getMessage()); }
        } finally { config(['database.connections.mysql.url' => $old]); }
        $this->assertSame($count, DB::table('users')->count()); $this->assertSame($before, $this->hashes());
    }

    public function test_complete_invoice_clearing_allocation_cycle_posts_once_without_legacy_mutation(): void
    {
        $f = $this->f; $s = app(AccountingSalesPosting::class); $l = app(AccountingLedger::class);
        $en = $this->actingAs($f->maker)->postJson($this->url('enrollments'), $f->enrollInput)->assertCreated()->json('id');
        $this->postJson($this->url('enrollments'), $f->enrollInput)->assertCreated()->assertJsonPath('id', $en);
        $this->postJson($this->url('enrollments').'/'.$en.'/approve')->assertUnprocessable();
        $this->actingAs($f->reviewer)->postJson($this->url('enrollments').'/'.$en.'/approve')->assertOk();
        [$invoice, $invoiceJournal] = $f->invoice($en);
        $issued = DB::table('accounting_sales_invoices')->find($invoice);
        $this->assertSame(900000, $issued->net_minor); $this->assertSame(126000, $issued->vat_minor); $this->assertSame(1026000, $issued->gross_minor);
        $payment = $f->payment(); $before = $this->hashes();
        $this->assertSame(1, DB::table('accounting_outbox')->count()); // Recorded cheque is not cleared cash.
        [$clearing, $cashJournal] = $f->clearing($en, $payment);
        $input = $f->common($en) + ['invoice_id' => $invoice, 'clearing_id' => $clearing, 'amount' => '5130.00'];
        $allocation = $this->actingAs($f->maker)->postJson($this->url('allocations'), $input)->assertCreated()->json('id');
        $journal = $this->actingAs($f->reviewer)->postJson($this->url('allocations').'/'.$allocation.'/approve')->assertOk()->json('id');
        $f->post($journal); $l->transition($f->entity, $journal, 'post', $f->maker);
        $this->postJson($this->url('allocations').'/'.$allocation.'/approve')->assertOk()->assertJsonPath('id', $journal);
        $this->assertSame(3, DB::table('accounting_outbox')->count()); $this->assertSame(3, DB::table('accounting_sales_events')->count());
        $this->assertSame(5, DB::table('accounting_customer_entries')->count());
        $tb = collect($l->trialBalance($f->entity, $f->maker)['data'])->keyBy('code');
        $this->assertSame('5130.00', $tb['1010']->balance); $this->assertSame('5130.00', $tb['1100']->balance);
        $this->assertSame('-9000.00', $tb['2300']->balance); $this->assertSame('-1260.00', $tb['2500']->balance);
        $this->assertFalse($tb->has('4100')); // No revenue recognition from invoice or cash alone.
        foreach (['1100', '2300'] as $code) {
            $entries = DB::table('accounting_customer_entries')->where('account_id', $f->accounts[$code])->get();
            $this->assertSame((int) $tb[$code]->debit_minor, $entries->sum('debit_minor'));
            $this->assertSame((int) $tb[$code]->credit_minor, $entries->sum('credit_minor'));
        }
        $this->assertSame($before, $this->hashes());
        $this->assertSame('issued', DB::table('accounting_sales_invoices')->find($invoice)->status);
        $overview = $s->overview($f->entity, $f->deal, $f->maker);
        $this->assertSame(513000, $overview['invoices']->first()->remaining_minor);
        $this->assertSame(0, $overview['clearings']->first()->remaining_minor);
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals/'.$invoiceJournal.'/reversal', [
            'command_key' => (string) Str::uuid(), 'period_id' => $f->period, 'policy_id' => $f->policy,
            'document_date' => '2026-12-08', 'accounting_date' => '2026-12-08', 'reason' => 'Cannot bypass customer source corrections'])->assertUnprocessable();
    }

    public function test_historical_receipts_are_not_enrolled_and_disabled_source_dependency_fails_closed(): void
    {
        $f = $this->f; $f->payment('1'); $before = $this->hashes();
        $this->actingAs($f->maker)->postJson($this->url('enrollments'), $f->enrollInput)->assertUnprocessable();
        $this->assertSame(0, DB::table('accounting_sales_enrollments')->count()); $this->assertSame($before, $this->hashes());
        config(['accounting.sales_posting_enabled' => false]);
        $this->postJson($this->url('enrollments'), $f->enrollInput)->assertStatus(503);
    }

    public function test_overallocation_duplicate_issue_and_source_field_injection_are_rejected(): void
    {
        $f = $this->f; $s = app(AccountingSalesPosting::class); $en = $f->enroll(); [$invoice] = $f->invoice($en); [$clearing] = $f->clearing($en);
        $a = $s->prepare($f->entity, 'allocations', $f->common($en) + ['invoice_id' => $invoice, 'clearing_id' => $clearing, 'amount' => '4000'], $f->maker);
        $s->approve($f->entity, 'allocations', $a, $f->reviewer); // Reserve even before the GL post.
        $this->actingAs($f->maker)->postJson($this->url('allocations'), $f->common($en) + ['invoice_id' => $invoice, 'clearing_id' => $clearing, 'amount' => '2000'])->assertUnprocessable();
        $candidate = $s->prepare($f->entity, 'invoices', $f->common($en) + ['crm_invoice_id' => $f->invoiceRef, 'tax_version_id' => $f->tax], $f->maker);
        $this->actingAs($f->reviewer)->postJson($this->url('invoices').'/'.$candidate.'/approve')->assertConflict();
        $this->actingAs($f->maker)->postJson($this->url('allocations'), $f->common($en) + ['invoice_id' => $invoice, 'clearing_id' => $clearing, 'amount' => '1', 'gross_minor' => 1])->assertUnprocessable();
        $this->assertSame(1, DB::table('accounting_sales_invoices')->where('status', 'issued')->count());
    }

    public function test_enrollment_fences_contract_changes_and_preserves_unenrolled_workflows(): void
    {
        $f = $this->f; $f->enroll(); $before = $this->hashes();
        $deal = (array) DB::table('deals')->find($f->deal);
        $input = array_intersect_key($deal, config('crm.resources.deals.fields')); $input['status'] = 'cancelled';
        try { app(CrmService::class)->save('deals', $input, $f->maker, $f->deal); $this->fail('Enrolled contract cancelled through legacy writer'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) { $this->assertSame(422, $e->getStatusCode()); }
        config(['accounting.sales_posting_enabled' => false]);
        try { $f->payment('1'); $this->fail('Disabled source used legacy writer'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) { $this->assertSame(503, $e->getStatusCode()); }
        $this->assertSame($before, $this->hashes());
    }

    public function test_closed_period_and_disabled_dependency_cannot_leave_partial_customer_entries(): void
    {
        $f = $this->f; $s = app(AccountingSalesPosting::class); $l = app(AccountingLedger::class); $en = $f->enroll();
        $invoice = $s->prepare($f->entity, 'invoices', $f->common($en) + ['crm_invoice_id' => $f->invoiceRef, 'tax_version_id' => $f->tax], $f->maker);
        $l->periodLock($f->entity, $f->period, ['status' => 'closed', 'reason' => 'Synthetic close before source issue'], $f->maker);
        $this->actingAs($f->reviewer)->postJson($this->url('invoices').'/'.$invoice.'/approve')->assertUnprocessable();
        $this->assertSame(0, DB::table('accounting_sales_events')->count());
        $l->periodLock($f->entity, $f->period, ['status' => 'open', 'reason' => 'Synthetic designated owner reopening'], $f->reviewer);
        $journal = $s->approve($f->entity, 'invoices', $invoice, $f->reviewer);
        config(['accounting.sales_posting_enabled' => false]);
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals/'.$journal.'/submit')->assertStatus(503);
        $this->assertSame('draft', DB::table('accounting_journals')->find($journal)->status);
        config(['accounting.sales_posting_enabled' => true]);
        $l->transition($f->entity, $journal, 'submit', $f->maker); $l->transition($f->entity, $journal, 'approve', $f->reviewer);
        config(['accounting.sales_posting_enabled' => false]);
        $readOnly = $s->overview($f->entity, $f->deal, $f->maker);
        $this->assertTrue($readOnly['enabled']); $this->assertFalse($readOnly['write_enabled']);
        $this->assertCount(1, $readOnly['invoices']);
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals/'.$journal.'/post')->assertStatus(503);
        $this->assertSame(0, DB::table('accounting_customer_entries')->count()); $this->assertSame(0, DB::table('accounting_outbox')->count());
        config(['accounting.sales_posting_enabled' => true]); $l->transition($f->entity, $journal, 'post', $f->maker);
        $this->assertSame(2, DB::table('accounting_customer_entries')->count());
    }

    public function test_duplicate_clearing_and_manual_control_bypass_are_rejected(): void
    {
        $f = $this->f; $s = app(AccountingSalesPosting::class); $en = $f->enroll(); $f->invoice($en); $payment = $f->payment();
        $input = $f->common($en) + ['payment_id' => $payment, 'cleared_on' => '2026-12-08', 'clearing_reference' => 'SYNTH-DUPLICATE-ONE', 'evidence_reference' => 'Synthetic actual statement reference'];
        $a = $s->prepare($f->entity, 'clearings', $input, $f->maker);
        $b = $s->prepare($f->entity, 'clearings', [...$input, 'command_key' => (string) Str::uuid(), 'clearing_reference' => 'SYNTH-DUPLICATE-TWO'], $f->maker);
        $s->approve($f->entity, 'clearings', $a, $f->reviewer);
        $this->actingAs($f->reviewer)->postJson($this->url('clearings').'/'.$b.'/approve')->assertConflict();
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals', [
            'command_key' => (string) Str::uuid(), 'period_id' => $f->period, 'policy_id' => $f->policy, 'document_date' => '2026-12-08', 'accounting_date' => '2026-12-08',
            'source_reference' => 'Forged manual customer posting', 'description' => 'Manual source cannot bypass customer controls', 'lines' => [
                ['account_id' => $f->accounts['1100'], 'debit' => '1', 'credit' => '0'], ['account_id' => $f->accounts['3100'], 'debit' => '0', 'credit' => '1']]])->assertUnprocessable();
        $this->assertSame(1, DB::table('accounting_sales_clearings')->where('status', 'confirmed')->count());
    }

    public function test_sales_snapshot_tampering_fails_closed_even_with_a_new_reviewed_journal_hash(): void
    {
        $f = $this->f; $s = app(AccountingSalesPosting::class); $l = app(AccountingLedger::class); $en = $f->enroll();
        $invoice = $s->prepare($f->entity, 'invoices', $f->common($en) + ['crm_invoice_id' => $f->invoiceRef, 'tax_version_id' => $f->tax], $f->maker);
        $journal = $s->approve($f->entity, 'invoices', $invoice, $f->reviewer);
        DB::table('accounting_journals')->where('id', $journal)->update(['description' => 'Simulated storage drift after source approval']);
        $l->transition($f->entity, $journal, 'submit', $f->maker); $l->transition($f->entity, $journal, 'approve', $f->reviewer);
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals/'.$journal.'/post')->assertConflict();
        $this->assertSame(0, DB::table('accounting_customer_entries')->count()); $this->assertSame(0, DB::table('accounting_outbox')->count());
    }

    public function test_source_permissions_and_exhibition_record_scope_are_enforced(): void
    {
        $f = $this->f;
        $outsider = \App\Models\User::factory()->create(['role' => 'finance', 'status' => 'active', 'record_scope' => 'own', 'all_exhibitions' => false]);
        app(AccountingLedger::class)->membership($f->entity, ['user_id' => $outsider->id, 'access' => true, 'reason' => 'Synthetic limited accounting member'], $f->maker);
        $this->actingAs($outsider)->getJson('/api/accounting/'.$f->entity.'/sales-ledger/'.$f->deal)->assertNotFound();
        $this->postJson($this->url('enrollments'), $f->enrollInput)->assertForbidden();
        $this->assertSame(0, DB::table('accounting_sales_enrollments')->count());
    }

    public function test_future_clearing_and_future_invoice_issue_are_not_actual_settlement_evidence(): void
    {
        $this->travelTo(new \Carbon\CarbonImmutable('2026-12-08 12:00:00', 'Africa/Cairo'));
        $f = $this->f; $s = app(AccountingSalesPosting::class); $en = $f->enroll(); $f->invoice($en); $payment = $f->payment('100');
        $future = app(AccountingLedger::class)->configure($f->entity, 'periods', ['name' => 'Synthetic future period', 'starts_on' => '2090-01-01', 'ends_on' => '2090-12-31'], $f->maker);
        $input = [...$f->common($en), 'period_id' => $future, 'document_date' => '2090-01-01', 'accounting_date' => '2090-01-01'];
        $this->actingAs($f->maker)->postJson($this->url('clearings'), $input + ['payment_id' => $payment, 'cleared_on' => '2090-01-01',
            'clearing_reference' => 'FUTURE-NOT-CLEARED', 'evidence_reference' => 'Future scheduled funds are not actual clearing evidence'])->assertUnprocessable();
        $invoice = $s->prepare($f->entity, 'invoices', [...$input, 'command_key' => (string) Str::uuid(), 'crm_invoice_id' => $f->invoiceRef, 'tax_version_id' => $f->tax], $f->maker);
        $this->actingAs($f->reviewer)->postJson($this->url('invoices').'/'.$invoice.'/approve')->assertUnprocessable();
        $this->assertSame(0, DB::table('accounting_sales_clearings')->count()); $this->assertSame(1, DB::table('accounting_outbox')->count());
    }

    public function test_finance_staff_with_explicit_entity_and_single_exhibition_access_complete_the_source_cycle(): void
    {
        $f = $this->f; $s = app(AccountingSalesPosting::class); $l = app(AccountingLedger::class);
        $maker = \App\Models\User::factory()->create(['role' => 'finance', 'status' => 'active', 'record_scope' => 'all', 'all_exhibitions' => false, 'authorization_scoped' => true]);
        $reviewer = \App\Models\User::factory()->create(['role' => 'finance', 'status' => 'active', 'record_scope' => 'all', 'all_exhibitions' => false, 'authorization_scoped' => true]);
        $event = DB::table('deals')->where('id', $f->deal)->value('exhibition_id');
        foreach ([$maker, $reviewer] as $user) {
            $l->membership($f->entity, ['user_id' => $user->id, 'access' => true, 'reason' => 'Synthetic assigned exhibition finance staff'], $f->maker);
            DB::table('exhibition_user')->insert(['user_id' => $user->id, 'exhibition_id' => $event, 'granted_by' => $f->maker->id, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('accounting_entities')->where('id', $f->entity)->update(['finance_owner_id' => $reviewer->id]);
        $en = $s->prepare($f->entity, 'enrollments', $f->enrollInput, $f->maker); $s->approve($f->entity, 'enrollments', $en, $reviewer);
        $post = function (int $journal) use ($f, $l, $maker, $reviewer) {
            $l->transition($f->entity, $journal, 'submit', $maker); $l->transition($f->entity, $journal, 'approve', $reviewer);
            $l->transition($f->entity, $journal, 'post', $maker);
        };
        $invoice = $this->actingAs($maker)->postJson($this->url('invoices'), $f->common($en) + ['crm_invoice_id' => $f->invoiceRef, 'tax_version_id' => $f->tax])->assertCreated()->json('id');
        $post($this->actingAs($reviewer)->postJson($this->url('invoices').'/'.$invoice.'/approve')->assertOk()->json('id'));
        $payment = $f->payment('100');
        $clearing = $s->prepare($f->entity, 'clearings', $f->common($en) + ['payment_id' => $payment, 'cleared_on' => '2026-12-08',
            'clearing_reference' => 'SYNTH-FINANCE-STAFF', 'evidence_reference' => 'Synthetic independently reviewed bank reference'], $maker);
        $post($s->approve($f->entity, 'clearings', $clearing, $reviewer));
        $allocation = $s->prepare($f->entity, 'allocations', $f->common($en) + ['invoice_id' => $invoice, 'clearing_id' => $clearing, 'amount' => '100'], $maker);
        $post($s->approve($f->entity, 'allocations', $allocation, $reviewer));
        $this->assertSame(3, DB::table('accounting_journals')->where('status', 'posted')->where('posted_by', $maker->id)->count());
        $this->assertSame(3, DB::table('accounting_outbox')->count()); $this->assertSame(5, DB::table('accounting_customer_entries')->count());
        $this->assertSame(0, $s->overview($f->entity, $f->deal, $maker)['clearings']->first()->remaining_minor);
    }

    public function test_database_control_guard_still_blocks_a_manual_journal_without_source_entries(): void
    {
        $f = $this->f; $l = app(AccountingLedger::class);
        $id = $l->draft($f->entity, ['command_key' => (string) Str::uuid(), 'period_id' => $f->period, 'policy_id' => $f->policy,
            'document_date' => '2026-12-08', 'accounting_date' => '2026-12-08', 'source_reference' => 'Synthetic untrusted storage drift',
            'description' => 'Source controls must still be protected by the database', 'lines' => [
                ['account_id' => $f->accounts['1010'], 'debit' => '1', 'credit' => '0'], ['account_id' => $f->accounts['3100'], 'debit' => '0', 'credit' => '1']]], $f->maker);
        DB::table('accounting_journal_lines')->where('journal_id', $id)->where('line_number', 1)->update(['account_id' => $f->accounts['1100']]);
        $l->transition($f->entity, $id, 'submit', $f->maker); $l->transition($f->entity, $id, 'approve', $f->reviewer);
        try { $l->transition($f->entity, $id, 'post', $f->maker); $this->fail('Unbound control posted'); }
        catch (\Illuminate\Database\QueryException $e) { $this->assertStringContainsString('Invalid accounting posting', $e->getMessage()); }
        $this->assertSame('approved', DB::table('accounting_journals')->find($id)->status);
        $this->assertSame(0, DB::table('accounting_outbox')->count()); $this->assertSame(0, DB::table('accounting_customer_entries')->count());
    }

    public function test_issued_sources_and_customer_entries_are_immutable_and_legacy_refund_cannot_bypass_them(): void
    {
        $f = $this->f; $en = $f->enroll(); [$invoice] = $f->invoice($en); $payment = $f->payment('100');
        $original = DB::table('accounting_sales_invoices')->find($invoice);
        try { DB::table('accounting_sales_invoices')->where('id', $invoice)->update(['gross_minor' => 1]); $this->fail('Issued source overwritten'); }
        catch (\Illuminate\Database\QueryException $e) { $this->assertStringContainsString('immutable', $e->getMessage()); }
        $this->assertEquals($original, DB::table('accounting_sales_invoices')->find($invoice));
        try { DB::table('accounting_customer_entries')->update(['debit_minor' => 1]); $this->fail('Customer history overwritten'); }
        catch (\Illuminate\Database\QueryException $e) { $this->assertStringContainsString('immutable', $e->getMessage()); }
        $workflow = app(\App\Services\WorkflowService::class)->request(['kind' => 'refund', 'deal_id' => $f->deal, 'payment_id' => $payment,
            'amount' => '50', 'reason' => 'Synthetic approved obligation is not cash execution'], $f->maker);
        $before = $this->hashes();
        try { app(\App\Services\WorkflowService::class)->review($workflow['id'], ['decision' => 'approved', 'review_note' => 'Synthetic forbidden legacy cash rewrite'], $f->reviewer); $this->fail('Legacy refund rewrote enrolled source'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) { $this->assertSame(422, $e->getStatusCode()); }
        $this->assertSame($before, $this->hashes());
        $this->assertSame('pending', DB::table('workflow_requests')->find($workflow['id'])->status);
    }
}
