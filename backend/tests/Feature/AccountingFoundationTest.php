<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccountingLedger;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccountingFoundationTest extends TestCase
{
    use RefreshDatabase;

    private User $maker;
    private User $reviewer;
    private AccountingLedger $ledger;
    private int $entity;
    private int $period;
    private int $policy;
    private int $bank;
    private int $capital;

    protected function setUp(): void
    {
        parent::setUp();
        config(['authorization.enabled' => true, 'accounting.enabled' => true, 'accounting.posting_enabled' => true]);
        $this->maker = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        $this->reviewer = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        $this->ledger = app(AccountingLedger::class);
        $this->entity = $this->ledger->createEntity(['code' => 'SYNTHETIC', 'name' => 'Synthetic accounting entity', 'finance_owner_id' => $this->reviewer->id], $this->maker);
        $this->period = $this->ledger->configure($this->entity, 'periods', ['name' => 'Synthetic period', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'], $this->maker);
        $this->policy = $this->ledger->configure($this->entity, 'policies', ['framework' => 'Synthetic reviewed test policy, not statutory compliance',
            'effective_from' => '2026-01-01', 'effective_to' => '2026-12-31', 'rules' => ['rounding' => 'HALF_UP',
                'recognition' => 'Synthetic evidenced performance obligations', 'commission_cost' => 'expense']], $this->maker);
        $this->ledger->approvePolicy($this->entity, $this->policy, $this->reviewer);
        $this->bank = $this->account('1010', 'asset', 'debit');
        $this->capital = $this->account('3010', 'equity', 'credit');
        // Synthetic, independently isolated cutover fixture; no operational activation endpoint exists.
        DB::table('accounting_entities')->where('id', $this->entity)->update(['cutover_date' => '2026-01-01', 'cutover_approved_at' => now()]);
    }

    private function account(string $code, string $type, string $normal, array $extra = []): int
    {
        return $this->ledger->configure($this->entity, 'accounts', ['code' => $code, 'name' => 'Synthetic '.$code,
            'type' => $type, 'normal_balance' => $normal, 'posting' => true, ...$extra], $this->maker);
    }

    private function input(array $extra = []): array
    {
        return ['command_key' => (string) Str::uuid(), 'period_id' => $this->period, 'policy_id' => $this->policy,
            'document_date' => '2026-12-07', 'accounting_date' => '2026-12-07', 'source_reference' => 'Synthetic owner contribution',
            'description' => 'Synthetic independently approved contribution, not revenue',
            'lines' => [['account_id' => $this->bank, 'debit' => '100.01', 'credit' => '0'],
                ['account_id' => $this->capital, 'debit' => '0', 'credit' => '100.01']], ...$extra];
    }

    private function approved(): int
    {
        $id = $this->ledger->draft($this->entity, $this->input(), $this->maker);
        $this->ledger->transition($this->entity, $id, 'submit', $this->maker);
        $this->ledger->transition($this->entity, $id, 'approve', $this->reviewer);
        return $id;
    }

    public function test_api_journey_posts_once_and_trial_balance_uses_posted_lines_only(): void
    {
        $input = $this->input();
        $id = $this->actingAs($this->maker)->postJson('/api/accounting/'.$this->entity.'/journals', $input)->assertCreated()->json('id');
        $this->postJson('/api/accounting/'.$this->entity.'/journals', $input)->assertCreated()->assertJsonPath('id', $id);
        $this->getJson('/api/accounting/'.$this->entity.'/trial-balance')->assertOk()->assertJsonPath('debit', '0.00');
        $this->postJson('/api/accounting/'.$this->entity.'/journals/'.$id.'/submit')->assertOk();
        $this->postJson('/api/accounting/'.$this->entity.'/journals/'.$id.'/approve')->assertUnprocessable();
        $this->actingAs($this->reviewer)->postJson('/api/accounting/'.$this->entity.'/journals/'.$id.'/approve')->assertOk();
        $this->actingAs($this->maker)->postJson('/api/accounting/'.$this->entity.'/journals/'.$id.'/post')->assertOk();
        $this->postJson('/api/accounting/'.$this->entity.'/journals/'.$id.'/post')->assertOk();
        $this->getJson('/api/accounting/'.$this->entity.'/trial-balance')->assertOk()->assertJsonPath('debit', '100.01')->assertJsonPath('credit', '100.01')->assertJsonPath('balanced', true);
        $this->assertSame(1, DB::table('accounting_outbox')->count());
        $this->assertSame(1, DB::table('accounting_audit_events')->where('action', 'journal.post')->count());
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertSame(0, DB::table('commission_ledger_entries')->count());
        $this->assertSame('EGP', DB::table('accounting_journals')->find($id)->currency);
    }

    public function test_invalid_money_unbalanced_lines_and_reused_payload_are_rejected(): void
    {
        $input = $this->input(); $id = $this->ledger->draft($this->entity, $input, $this->maker);
        $this->actingAs($this->maker)->postJson('/api/accounting/'.$this->entity.'/journals', [...$input, 'description' => 'Different financial command'])->assertConflict();
        foreach (['1.001', '-1', '1e3', '1,000', 'Infinity', 1.01] as $invalid) {
            $bad = $this->input(); $bad['lines'][0]['debit'] = $invalid;
            $this->postJson('/api/accounting/'.$this->entity.'/journals', $bad)->assertUnprocessable();
        }
        $bad = $this->input(); $bad['lines'][1]['credit'] = '99.99';
        $this->postJson('/api/accounting/'.$this->entity.'/journals', $bad)->assertUnprocessable();
        $this->assertSame(1, DB::table('accounting_journals')->count());
        $this->assertSame('draft', DB::table('accounting_journals')->find($id)->status);
    }

    public function test_grouping_control_and_other_entity_accounts_are_not_postable_manually(): void
    {
        $group = $this->account('1000', 'asset', 'debit', ['posting' => false]);
        $control = $this->account('1100', 'asset', 'debit', ['control_ledger' => 'customer']);
        $other = $this->ledger->createEntity(['code' => 'OTHER', 'name' => 'Synthetic other entity', 'finance_owner_id' => $this->reviewer->id], $this->maker);
        $foreign = $this->ledger->configure($other, 'accounts', ['code' => 'BANK', 'name' => 'Other entity bank', 'type' => 'asset', 'normal_balance' => 'debit', 'posting' => true], $this->maker);
        foreach ([$group, $control, $foreign] as $account) {
            $input = $this->input(); $input['lines'][0]['account_id'] = $account;
            $this->actingAs($this->maker)->postJson('/api/accounting/'.$this->entity.'/journals', $input)->assertUnprocessable();
        }
        $this->assertSame(0, DB::table('accounting_journals')->count());
    }

    public function test_closed_period_policy_effective_dates_and_disabled_cutover_fail_closed(): void
    {
        $id = $this->approved(); $url = '/api/accounting/'.$this->entity.'/journals/'.$id.'/post';
        DB::table('accounting_periods')->where('id', $this->period)->update(['status' => 'closed']);
        $this->actingAs($this->maker)->postJson($url)->assertUnprocessable();
        DB::table('accounting_periods')->where('id', $this->period)->update(['status' => 'open']);
        config(['accounting.posting_enabled' => false]); $this->postJson($url)->assertStatus(503);
        config(['accounting.posting_enabled' => true]);
        DB::table('accounting_entities')->where('id', $this->entity)->update(['cutover_approved_at' => null]);
        $this->postJson($url)->assertStatus(503);
        $this->assertSame('approved', DB::table('accounting_journals')->find($id)->status);
        $this->assertSame(0, DB::table('accounting_outbox')->count());
    }

    public function test_submitted_lines_approved_policy_and_posted_journal_are_database_immutable(): void
    {
        $id = $this->approved();
        foreach ([fn () => DB::table('accounting_journal_lines')->where('journal_id', $id)->update(['debit_minor' => 1]),
            fn () => DB::table('accounting_policy_versions')->where('id', $this->policy)->update(['framework' => 'Changed history'])] as $operation) {
            try { $operation(); $this->fail('History mutation accepted'); } catch (QueryException $e) { $this->assertStringContainsString('45000', $e->getMessage()); }
        }
        $this->ledger->transition($this->entity, $id, 'post', $this->maker);
        try { DB::table('accounting_journals')->where('id', $id)->update(['description' => 'Changed']); $this->fail('Posted mutation accepted'); }
        catch (QueryException $e) { $this->assertStringContainsString('45000', $e->getMessage()); }
        try { DB::table('accounting_journals')->where('id', $id)->delete(); $this->fail('Number deleted'); }
        catch (QueryException $e) { $this->assertStringContainsString('45000', $e->getMessage()); }
        $this->assertSame('100.01', $this->ledger->trialBalance($this->entity, $this->maker)['debit']);
    }

    public function test_membership_exhibition_and_action_permissions_are_enforced_server_side(): void
    {
        $id = $this->approved();
        $finance = User::factory()->create(['role' => 'finance', 'status' => 'active', 'all_exhibitions' => false]);
        $sales = User::factory()->create(['role' => 'sales', 'status' => 'active']);
        $this->actingAs($sales)->getJson('/api/accounting')->assertForbidden();
        $this->actingAs($finance)->getJson('/api/accounting?entity_id='.$this->entity)->assertNotFound();
        DB::table('accounting_entity_memberships')->insert(['entity_id' => $this->entity, 'user_id' => $finance->id, 'granted_by' => $this->maker->id, 'created_at' => now()]);
        $this->getJson('/api/accounting/'.$this->entity.'/journals/'.$id)->assertNotFound();
        $this->postJson('/api/accounting/'.$this->entity.'/journals/'.$id.'/post')->assertNotFound();
        $this->getJson('/api/accounting/'.$this->entity.'/trial-balance')->assertOk()->assertJsonPath('debit', '0.00');
    }

    public function test_outbox_failure_rolls_back_posting_and_audit_as_one_transaction(): void
    {
        $id = $this->approved(); $before = DB::table('accounting_audit_events')->count();
        DB::listen(function ($event) {
            if (str_contains($event->sql, 'insert into `accounting_outbox`')) { throw new \RuntimeException('Synthetic outbox storage failure'); }
        });
        try { $this->ledger->transition($this->entity, $id, 'post', $this->maker); $this->fail('Expected synthetic failure'); }
        catch (\RuntimeException $e) { $this->assertSame('Synthetic outbox storage failure', $e->getMessage()); }
        $this->assertSame('approved', DB::table('accounting_journals')->find($id)->status);
        $this->assertSame(0, DB::table('accounting_outbox')->count());
        $this->assertSame($before, DB::table('accounting_audit_events')->count());
        $this->assertSame('0.00', $this->ledger->trialBalance($this->entity, $this->maker)['debit']);
    }

    public function test_period_overlap_and_policy_expiry_are_rejected_without_posting(): void
    {
        $this->actingAs($this->maker)->postJson('/api/accounting/'.$this->entity.'/configuration/periods',
            ['name' => 'Overlapping synthetic period', 'starts_on' => '2026-12-01', 'ends_on' => '2027-01-31'])->assertUnprocessable();
        $next = $this->ledger->configure($this->entity, 'periods', ['name' => 'Next synthetic period', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31'], $this->maker);
        $id = $this->ledger->draft($this->entity, $this->input(['period_id' => $next, 'accounting_date' => '2027-01-05']), $this->maker);
        $this->ledger->transition($this->entity, $id, 'submit', $this->maker);
        $this->ledger->transition($this->entity, $id, 'approve', $this->reviewer);
        $this->postJson('/api/accounting/'.$this->entity.'/journals/'.$id.'/post')->assertUnprocessable();
        $this->assertSame(0, DB::table('accounting_outbox')->count());
    }

    public function test_proposed_chart_import_creates_configuration_only_and_never_overwrites_existing_accounts(): void
    {
        $entity = $this->ledger->createEntity(['code' => 'CHART', 'name' => 'Synthetic empty chart', 'finance_owner_id' => $this->reviewer->id], $this->maker);
        $url = '/api/accounting/'.$entity.'/configuration/chart-proposal';
        $this->actingAs($this->maker)->postJson($url)->assertOk()->assertJsonPath('policy_approved', false);
        $before = DB::table('accounting_accounts')->where('entity_id', $entity)->count();
        $this->assertGreaterThan(50, $before);
        $this->postJson($url)->assertConflict();
        $this->assertSame($before, DB::table('accounting_accounts')->where('entity_id', $entity)->count());
        $this->assertSame(0, DB::table('accounting_journals')->count());
        $this->assertSame(0, DB::table('invoices')->count());
        $this->assertSame(0, DB::table('expenses')->count());
        $this->assertNull(DB::table('accounting_entities')->find($entity)->cutover_approved_at);
    }

    public function test_linked_reversal_is_a_new_independently_reviewed_journal_not_a_cash_refund(): void
    {
        $id = $this->approved(); $this->ledger->transition($this->entity, $id, 'post', $this->maker);
        $original = DB::table('accounting_journals')->find($id);
        $input = ['command_key' => (string) Str::uuid(), 'period_id' => $this->period, 'policy_id' => $this->policy,
            'document_date' => '2026-12-08', 'accounting_date' => '2026-12-08', 'reason' => 'Synthetic independent GL reversal, not an executed refund'];
        $reverse = $this->ledger->reverse($this->entity, $id, $input, $this->maker);
        $this->assertSame($reverse, $this->ledger->reverse($this->entity, $id, $input, $this->maker));
        $this->assertSame('100.01', $this->ledger->trialBalance($this->entity, $this->maker)['debit']);
        $this->actingAs($this->maker)->postJson('/api/accounting/'.$this->entity.'/journals/'.$id.'/reversal', [...$input, 'command_key' => (string) Str::uuid()])->assertConflict();
        $this->ledger->transition($this->entity, $reverse, 'submit', $this->maker);
        $this->ledger->transition($this->entity, $reverse, 'approve', $this->reviewer);
        $this->ledger->transition($this->entity, $reverse, 'post', $this->maker);
        foreach ($this->ledger->trialBalance($this->entity, $this->maker)['data'] as $row) { $this->assertSame('0.00', $row->balance); }
        $this->assertEquals($original, DB::table('accounting_journals')->find($id));
        $this->assertSame(0, DB::table('workflow_requests')->count());
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertSame(2, DB::table('accounting_outbox')->count());
    }

    public function test_period_posting_lock_and_finance_owner_reopening_are_audited(): void
    {
        $id = $this->approved();
        $this->ledger->periodLock($this->entity, $this->period, ['status' => 'closed', 'reason' => 'Synthetic approved posting freeze'], $this->maker);
        $this->actingAs($this->maker)->postJson('/api/accounting/'.$this->entity.'/journals/'.$id.'/post')->assertUnprocessable();
        $url = '/api/accounting/'.$this->entity.'/periods/'.$this->period.'/posting-lock';
        $this->postJson($url, ['status' => 'open', 'reason' => 'Maker cannot reopen this period'])->assertForbidden();
        $this->actingAs($this->reviewer)->postJson($url, ['status' => 'open', 'reason' => 'Synthetic finance owner reviewed reopening'])->assertOk()->assertJsonPath('certified_close', false);
        $this->ledger->transition($this->entity, $id, 'post', $this->maker);
        $this->assertSame(1, DB::table('accounting_audit_events')->where('action', 'period.closed')->count());
        $this->assertSame(1, DB::table('accounting_audit_events')->where('action', 'period.open')->count());
    }

    public function test_membership_grants_revoke_access_without_granting_roles_or_leaking_staff(): void
    {
        $finance = User::factory()->create(['role' => 'finance', 'status' => 'active', 'record_scope' => 'own', 'all_exhibitions' => false]);
        $url = '/api/accounting/'.$this->entity.'/memberships';
        $input = ['user_id' => $finance->id, 'access' => true, 'reason' => 'Synthetic approved entity assignment'];
        $this->actingAs($finance)->getJson('/api/accounting?entity_id='.$this->entity)->assertNotFound();
        $this->postJson($url, $input)->assertForbidden();
        $this->actingAs($this->maker)->postJson($url, $input)->assertOk();
        $this->postJson($url, $input)->assertOk();
        $this->assertSame(1, DB::table('accounting_audit_events')->where('action', 'membership.granted')->count());
        $this->actingAs($finance)->getJson('/api/accounting?entity_id='.$this->entity)->assertOk()->assertJsonMissingPath('memberships');
        $this->postJson($url, [...$input, 'access' => false])->assertForbidden();
        $this->assertSame('finance', $finance->fresh()->role);
        $this->assertFalse((bool) $finance->fresh()->all_exhibitions);
        $this->actingAs($this->maker)->postJson($url, [...$input, 'access' => false])->assertOk();
        $this->postJson($url, [...$input, 'access' => false])->assertOk();
        $this->assertSame(1, DB::table('accounting_audit_events')->where('action', 'membership.revoked')->count());
        $this->actingAs($finance)->getJson('/api/accounting?entity_id='.$this->entity)->assertNotFound();
        $this->actingAs($this->maker)->postJson($url, [...$input, 'user_id' => $this->reviewer->id, 'access' => false])->assertUnprocessable();
        $inactive = User::factory()->create(['role' => 'finance', 'status' => 'inactive']);
        $this->postJson($url, [...$input, 'user_id' => $inactive->id])->assertUnprocessable();
        $this->postJson($url, [...$input, 'access' => true, 'role' => 'super_admin'])->assertUnprocessable();
    }

    public function test_tax_versions_require_independent_approval_and_preserve_original_effectivity(): void
    {
        $this->travelTo(new \Carbon\CarbonImmutable('2026-12-08 12:00:00', 'Africa/Cairo'));
        $g = app(\App\Services\AccountingGovernance::class);
        $input = ['code' => 'SYNTH_TAX', 'name' => 'Synthetic test tax, not a statutory rate', 'treatment' => 'standard', 'rate' => '14.00000000',
            'input_recoverable' => true, 'effective_from' => '2026-01-01', 'effective_to' => null, 'change_reason' => 'Synthetic reviewed tax assumption only'];
        $url = '/api/accounting/'.$this->entity.'/configuration/tax_code_versions';
        $first = $this->actingAs($this->maker)->postJson($url, $input)->assertCreated()->json('id');
        $approve = '/api/accounting/'.$this->entity.'/tax-versions/'.$first.'/approve';
        $this->postJson($approve)->assertForbidden();
        $this->actingAs($this->reviewer)->postJson($approve)->assertOk();
        $original = DB::table('accounting_tax_code_versions')->find($first);
        $next = $g->taxDraft($this->entity, [...$input, 'rate' => '15', 'effective_from' => '2026-12-15', 'supersedes_id' => $first], $this->maker);
        $g->approve($this->entity, $next, 'tax', $this->reviewer);
        $this->assertSame($first, $g->effective('tax', $this->entity, '2026-12-14', 'SYNTH_TAX')->id);
        $this->assertSame($next, $g->effective('tax', $this->entity, '2026-12-15', 'SYNTH_TAX')->id);
        $this->assertEquals($original, DB::table('accounting_tax_code_versions')->find($first));
        $this->actingAs($this->maker)->postJson($url, [...$input, 'rate' => 14])->assertUnprocessable();
        $this->postJson($url, [...$input, 'treatment' => 'exempt'])->assertUnprocessable();
        $this->postJson($url, [...$input, 'rate' => '101'])->assertUnprocessable();
        $this->postJson($url, [...$input, 'code' => 'ZERO_REVIEW', 'input_recoverable' => true, 'treatment' => 'zero', 'rate' => '0'])->assertCreated();
        $overlap = $g->taxDraft($this->entity, $input, $this->maker);
        $this->actingAs($this->reviewer)->postJson('/api/accounting/'.$this->entity.'/tax-versions/'.$overlap.'/approve')->assertUnprocessable();
        $self = $g->taxDraft($this->entity, [...$input, 'code' => 'SELF'], $this->reviewer);
        $this->postJson('/api/accounting/'.$this->entity.'/tax-versions/'.$self.'/approve')->assertUnprocessable();
        $this->expectException(QueryException::class);
        DB::table('accounting_tax_code_versions')->where('id', $first)->update(['rate' => '1']);
    }

    public function test_prospective_policy_successor_blocks_old_version_without_rewriting_history(): void
    {
        $this->travelTo(new \Carbon\CarbonImmutable('2026-12-08 12:00:00', 'Africa/Cairo'));
        $original = DB::table('accounting_policy_versions')->find($this->policy);
        $new = $this->ledger->configure($this->entity, 'policies', ['framework' => 'Synthetic future reviewed policy', 'effective_from' => '2026-12-15',
            'effective_to' => null, 'supersedes_id' => $this->policy, 'change_reason' => 'Synthetic prospective recognition clarification',
            'rules' => ['rounding' => 'HALF_UP', 'recognition' => 'Synthetic future performance documentation', 'commission_cost' => 'expense']], $this->maker);
        $this->ledger->approvePolicy($this->entity, $new, $this->reviewer);
        $this->assertEquals($original, DB::table('accounting_policy_versions')->find($this->policy));
        $this->assertSame($this->policy, app(\App\Services\AccountingGovernance::class)->effective('policy', $this->entity, '2026-12-14')->id);
        $input = $this->input(['accounting_date' => '2026-12-15']);
        $id = $this->ledger->draft($this->entity, $input, $this->maker);
        $this->ledger->transition($this->entity, $id, 'submit', $this->maker); $this->ledger->transition($this->entity, $id, 'approve', $this->reviewer);
        $this->actingAs($this->maker)->postJson('/api/accounting/'.$this->entity.'/journals/'.$id.'/post')->assertUnprocessable();
        $good = $this->ledger->draft($this->entity, $this->input(['policy_id' => $new, 'accounting_date' => '2026-12-15']), $this->maker);
        $this->ledger->transition($this->entity, $good, 'submit', $this->maker); $this->ledger->transition($this->entity, $good, 'approve', $this->reviewer);
        $this->ledger->transition($this->entity, $good, 'post', $this->maker);
        $this->assertSame(1, DB::table('accounting_outbox')->count());
    }

    public function test_rejection_and_linked_correction_replay_preserve_review_history(): void
    {
        $id = $this->ledger->draft($this->entity, $this->input(), $this->maker);
        $this->ledger->transition($this->entity, $id, 'submit', $this->maker);
        $url = '/api/accounting/'.$this->entity.'/journals/'.$id;
        $reason = ['reason' => 'Synthetic reviewer requires a corrected description'];
        $this->actingAs($this->maker)->postJson($url.'/reject', $reason)->assertUnprocessable();
        $this->actingAs($this->reviewer)->postJson($url.'/reject', $reason)->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->postJson($url.'/reject', $reason)->assertOk();
        $this->postJson($url.'/reject', ['reason' => 'Different reason must not replace original'])->assertConflict();
        $original = DB::table('accounting_journals')->find($id);
        $unrelated = $this->input(['description' => 'Synthetic unrelated draft must never be relinked']);
        $this->ledger->draft($this->entity, $unrelated, $this->maker);
        $this->actingAs($this->maker)->postJson($url.'/correction', $unrelated)->assertConflict();
        $input = $this->input(['description' => 'Synthetic corrected independently reviewed description']);
        $new = $this->actingAs($this->maker)->postJson($url.'/correction', $input)->assertCreated()->json('id');
        $this->postJson($url.'/correction', $input)->assertCreated()->assertJsonPath('id', $new);
        $this->postJson($url.'/correction', [...$input, 'command_key' => (string) Str::uuid()])->assertConflict();
        $this->ledger->transition($this->entity, $new, 'submit', $this->maker);
        $this->ledger->transition($this->entity, $new, 'approve', $this->reviewer); $this->ledger->transition($this->entity, $new, 'post', $this->maker);
        $this->assertEquals($original, DB::table('accounting_journals')->find($id));
        $this->assertSame($id, DB::table('accounting_journals')->find($new)->corrects_id);
        $this->assertSame(1, DB::table('accounting_outbox')->count());
        $this->assertSame(1, DB::table('accounting_audit_events')->where('action', 'journal.rejected')->count());
        $this->expectException(QueryException::class);
        DB::table('accounting_journals')->where('id', $id)->update(['description' => 'Overwrite rejected history']);
    }

    public function test_previous_version_snapshot_hash_remains_compatible_for_ordinary_journals(): void
    {
        $id = $this->ledger->draft($this->entity, $this->input(), $this->maker);
        $j = DB::table('accounting_journals')->find($id);
        $header = [];
        foreach (['entity_id', 'period_id', 'policy_id', 'currency', 'document_date', 'accounting_date', 'exhibition_id', 'source_type', 'source_reference', 'description', 'reverses_id'] as $field) {
            $header[$field] = $j->$field;
        }
        $lines = DB::table('accounting_journal_lines')->where('journal_id', $id)->orderBy('line_number')->get(['line_number', 'account_id', 'debit_minor', 'credit_minor', 'cost_center_id', 'description'])->all();
        $previousHash = hash('sha256', json_encode([$header, $lines], JSON_THROW_ON_ERROR));
        $this->ledger->transition($this->entity, $id, 'submit', $this->maker);
        $this->assertSame($previousHash, DB::table('accounting_journals')->find($id)->snapshot_sha256);
        $this->ledger->transition($this->entity, $id, 'approve', $this->reviewer); $this->ledger->transition($this->entity, $id, 'post', $this->maker);
        $this->assertSame($previousHash, DB::table('accounting_journals')->find($id)->snapshot_sha256);
    }

    public function test_sales_bridge_reconciles_sources_without_issuing_or_posting_and_snapshots_replay(): void
    {
        $fixture = ['clients' => ['name' => 'Synthetic sales source', 'contact_person' => 'Synthetic contact', 'email' => 'source@example.test', 'type' => 'exhibitor', 'status' => 'active'],
            'exhibitions' => ['name' => 'Synthetic integration expo', 'start_date' => '2027-01-01', 'end_date' => '2027-01-03', 'location' => 'Synthetic', 'currency' => 'EGP', 'status' => 'planning']];
        $ids = []; foreach ($fixture as $table => $data) { $ids[$table] = DB::table($table)->insertGetId([...$data, 'created_by' => $this->maker->id, 'created_at' => now(), 'updated_at' => now()]); }
        $deal = DB::table('deals')->insertGetId(['name' => 'Synthetic sales reconciliation', 'client_id' => $ids['clients'], 'exhibition_id' => $ids['exhibitions'],
            'salesperson_id' => $this->maker->id, 'type' => 'booth', 'currency' => 'EGP', 'amount' => '1140.00', 'base_price' => '1000.00', 'tax_percentage' => '14',
            'discount_percentage' => '0', 'commission_percentage' => '5', 'status' => 'closed_won', 'created_by' => $this->maker->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['A', 'B'] as $ref) { DB::table('invoices')->insert(['name' => 'Synthetic '.$ref, 'deal_id' => $deal, 'due_date' => '2027-01-01', 'created_by' => $this->maker->id]); }
        $schedule = DB::table('payment_schedules')->insertGetId(['name' => 'Synthetic schedule', 'deal_id' => $deal, 'amount' => '1140.00', 'due_date' => '2027-01-01', 'created_by' => $this->maker->id]);
        DB::table('payments')->insert(['name' => 'Synthetic pending cheque', 'payment_schedule_id' => $schedule, 'amount' => '100.00', 'paid_date' => '2026-12-08', 'method' => 'cheque', 'created_by' => $this->maker->id]);
        $url = '/api/accounting/'.$this->entity.'/sales/'.$deal;
        $before = DB::table('deals')->find($deal);
        $result = $this->actingAs($this->maker)->getJson($url)->assertOk()->assertJsonPath('posting_supported', false)
            ->assertJsonPath('source.contract.gross', '1140.00')->assertJsonPath('source.contract.net', '1000.00')->assertJsonPath('source.recorded_payment_total', '100.00')->json();
        $hash = ['source_sha256' => $result['source_sha256']];
        $id = $this->postJson($url.'/snapshots', $hash)->assertCreated()->assertJsonPath('gl_posted', false)->json('id');
        $this->postJson($url.'/snapshots', $hash)->assertCreated()->assertJsonPath('id', $id);
        DB::table('payments')->where('payment_schedule_id', $schedule)->update(['amount' => '101.00']);
        $this->postJson($url.'/snapshots', $hash)->assertConflict();
        $this->assertSame(0, DB::table('accounting_journals')->count());
        $this->assertSame(0, DB::table('accounting_outbox')->count());
        $this->assertSame(1, DB::table('accounting_sales_snapshots')->count());
        $this->assertEquals($before, DB::table('deals')->find($deal));
        $outsider = User::factory()->create(['role' => 'finance', 'status' => 'active', 'record_scope' => 'own', 'all_exhibitions' => false]);
        $this->ledger->membership($this->entity, ['user_id' => $outsider->id, 'access' => true, 'reason' => 'Synthetic scoped integration reviewer'], $this->maker);
        $this->actingAs($outsider)->getJson($url)->assertNotFound();
    }

    public function test_disabled_accounting_is_discoverable_but_cannot_write_or_leak_entities(): void
    {
        $this->getJson('/api/accounting')->assertUnauthorized();
        config(['accounting.enabled' => false, 'accounting.posting_enabled' => false]);
        $this->actingAs($this->maker)->getJson('/api/accounting')->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('entities', []);
        $this->postJson('/api/accounting/entities', ['code' => 'UNAUTHORIZED', 'name' => 'Must not be created', 'finance_owner_id' => $this->reviewer->id])->assertForbidden();
        $this->assertSame(1, DB::table('accounting_entities')->count());
    }

    public function test_own_record_scope_is_not_bypassed_by_finance_role_or_all_exhibition_access(): void
    {
        $id = $this->approved();
        $this->ledger->transition($this->entity, $id, 'post', $this->maker);
        $finance = User::factory()->create(['role' => 'finance', 'status' => 'active', 'record_scope' => 'own', 'all_exhibitions' => true]);
        DB::table('accounting_entity_memberships')->insert(['entity_id' => $this->entity, 'user_id' => $finance->id, 'granted_by' => $this->maker->id, 'created_at' => now()]);
        $this->actingAs($finance)->getJson('/api/accounting/'.$this->entity.'/journals/'.$id)->assertNotFound();
        $this->postJson('/api/accounting/'.$this->entity.'/journals/'.$id.'/post')->assertNotFound();
        $this->getJson('/api/accounting/'.$this->entity.'/trial-balance')->assertOk()->assertJsonPath('debit', '0.00');
        DB::table('user_permission_overrides')->insert(['user_id' => $finance->id, 'permission' => 'accounting.view_all',
            'allowed' => true, 'granted_by' => $this->maker->id, 'created_at' => now(), 'updated_at' => now()]);
        $finance->forceFill(['auth_version' => $finance->auth_version + 1])->save();
        $this->actingAs($finance->fresh())->getJson('/api/accounting/'.$this->entity.'/journals/'.$id)->assertOk();
        $this->getJson('/api/accounting/'.$this->entity.'/trial-balance')->assertOk()->assertJsonPath('debit', '100.01');
    }
}
