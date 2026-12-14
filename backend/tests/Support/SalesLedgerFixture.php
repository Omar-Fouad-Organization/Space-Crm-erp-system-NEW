<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\{AccountingLedger, AccountingGovernance, AccountingSalesPosting, CrmService};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Synthetic only. Never a database seeder or an operational activation mechanism. */
class SalesLedgerFixture
{
    public User $maker; public User $reviewer;
    public int $entity; public int $period; public int $policy; public int $tax; public int $deal; public int $invoiceRef; public int $schedule;
    public array $accounts; public array $enrollInput;

    public function __construct(array $policyRules = [], string $commissionRate = '5', string $entityCode = 'SYNTH_SALES', ?string $fixtureLabel = null)
    {
        if (!app()->environment('testing') || config('database.connections.mysql.host') !== '127.0.0.1'
            || !empty(config('database.connections.mysql.url'))) { throw new \RuntimeException('Synthetic sales fixtures require an isolated testing connection.'); }
        $database = DB::selectOne('SELECT DATABASE() AS n')->n;
        if ($database !== 'space_crm_test' && !preg_match('/^acct_ui_[a-z0-9]+$/D', $database)) {
            throw new \RuntimeException('Refusing sales fixture outside an explicitly disposable database.');
        }
        config(['authorization.enabled' => true, 'accounting.enabled' => true, 'accounting.posting_enabled' => true,
            'accounting.sales_posting_enabled' => true, 'commission_ledger.enabled' => false]);
        $this->maker = User::factory()->create(['name' => 'Synthetic Sales Maker', 'role' => 'super_admin', 'status' => 'active']);
        $this->reviewer = User::factory()->create(['name' => 'Synthetic Sales Reviewer', 'role' => 'super_admin', 'status' => 'active']);
        $l = app(AccountingLedger::class); $g = app(AccountingGovernance::class); $c = app(CrmService::class);
        $this->entity = $l->createEntity(['code' => $entityCode, 'name' => 'Synthetic sales ledger', 'finance_owner_id' => $this->reviewer->id], $this->maker);
        $l->installChart($this->entity, $this->maker);
        $this->accounts = DB::table('accounting_accounts')->where('entity_id', $this->entity)->pluck('id', 'code')->all();
        $this->period = $l->configure($this->entity, 'periods', ['name' => 'Synthetic 2026 period', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'], $this->maker);
        $this->policy = $l->configure($this->entity, 'policies', ['framework' => 'Synthetic reviewed invoice-date policy, not statutory compliance',
            'effective_from' => '2026-01-01', 'rules' => ['rounding' => 'HALF_UP', 'recognition' => 'Synthetic booth consideration deferred until performance evidence', 'commission_cost' => 'expense', ...$policyRules]], $this->maker);
        $l->approvePolicy($this->entity, $this->policy, $this->reviewer);
        $this->tax = $g->taxDraft($this->entity, ['code' => 'SYNTH_VAT', 'name' => 'Synthetic rate only', 'treatment' => 'standard', 'rate' => '14',
            'input_recoverable' => false, 'effective_from' => '2026-01-01', 'change_reason' => 'Synthetic approved test tax setting'], $this->maker);
        $g->approve($this->entity, $this->tax, 'tax', $this->reviewer);
        DB::table('accounting_entities')->where('id', $this->entity)->update(['cutover_date' => '2026-12-08', 'cutover_approved_at' => now()]);
        $client = $c->save('clients', ['name' => $fixtureLabel ? $fixtureLabel.' customer' : ($entityCode === 'SYNTH_SALES' ? 'Synthetic sales customer' : 'Synthetic historical customer'), 'contact_person' => 'Synthetic contact', 'email' => 'sales@example.test', 'type' => 'exhibitor', 'status' => 'active'], $this->maker);
        $event = $c->save('exhibitions', ['name' => 'Synthetic sales event', 'start_date' => '2027-01-01', 'end_date' => '2027-01-03', 'location' => 'Synthetic venue', 'currency' => 'EGP', 'status' => 'planning'], $this->maker);
        $booth = $c->save('booths', ['name' => 'Synthetic sales booth', 'exhibition_id' => $event['id'], 'size_sqm' => '20', 'price' => '10000', 'currency' => 'EGP'], $this->maker);
        // Model the original policy for synthetic pre-cutover deals without trusting a client rate.
        $key = 'crm.resources.deals.fields.commission_percentage.default';
        $current = config($key);
        try {
            config([$key => $commissionRate]);
            $deal = $c->save('deals', ['name' => $fixtureLabel ? $fixtureLabel.' deal' : ($entityCode === 'SYNTH_SALES' ? 'Synthetic sales deal' : 'Synthetic historical customer deal'), 'client_id' => $client['id'], 'exhibition_id' => $event['id'], 'booth_id' => $booth['id'],
                'salesperson_id' => $this->maker->id, 'type' => 'booth', 'currency' => 'EGP', 'base_price' => '10000', 'discount_percentage' => '10',
                'tax_percentage' => '14', 'amount' => '10260', 'status' => 'closed_won'], $this->maker);
        } finally {
            config([$key => $current]);
        }
        $this->deal = $deal['id'];
        $this->invoiceRef = $c->save('invoices', ['name' => $fixtureLabel ? $fixtureLabel.' invoice' : ($entityCode === 'SYNTH_SALES' ? 'Synthetic internal invoice reference' : 'Synthetic historical customer invoice'), 'deal_id' => $this->deal, 'due_date' => '2027-01-01'], $this->maker)['id'];
        $this->schedule = $c->save('payment_schedules', ['name' => $fixtureLabel ? $fixtureLabel.' installment' : ($entityCode === 'SYNTH_SALES' ? 'Synthetic installment' : 'Synthetic historical customer installment'), 'deal_id' => $this->deal, 'amount' => '10260', 'due_date' => '2027-01-01'], $this->maker)['id'];
        $this->enrollInput = ['command_key' => (string) Str::uuid(), 'deal_id' => $this->deal, 'starts_on' => '2026-12-08',
            'opening_reference' => 'Synthetic verified zero opening and no historical receipt import', 'reason' => 'Synthetic reviewed invoice tax point and source mappings',
            'receivable_account_id' => $this->accounts['1100'], 'liability_account_id' => $this->accounts['2300'],
            'bank_account_id' => $this->accounts['1010'], 'tax_account_id' => $this->accounts['2500']];
    }

    public function common(int $enrollment): array
    {
        return ['command_key' => (string) Str::uuid(), 'enrollment_id' => $enrollment, 'period_id' => $this->period, 'policy_id' => $this->policy,
            'document_date' => '2026-12-08', 'accounting_date' => '2026-12-08', 'reason' => 'Synthetic independently reviewed sales source'];
    }

    public function enroll(): int
    {
        $s = app(AccountingSalesPosting::class); $id = $s->prepare($this->entity, 'enrollments', $this->enrollInput, $this->maker);
        $s->approve($this->entity, 'enrollments', $id, $this->reviewer); return $id;
    }

    public function post(int $journal): void
    {
        $l = app(AccountingLedger::class); $l->transition($this->entity, $journal, 'submit', $this->maker);
        $l->transition($this->entity, $journal, 'approve', $this->reviewer); $l->transition($this->entity, $journal, 'post', $this->maker);
    }

    public function invoice(int $enrollment): array
    {
        $s = app(AccountingSalesPosting::class); $id = $s->prepare($this->entity, 'invoices', $this->common($enrollment) + ['crm_invoice_id' => $this->invoiceRef, 'tax_version_id' => $this->tax], $this->maker);
        $journal = $s->approve($this->entity, 'invoices', $id, $this->reviewer); $this->post($journal); return [$id, $journal];
    }

    public function payment(string $amount = '5130'): int
    {
        return app(CrmService::class)->save('payments', ['name' => 'Synthetic recorded cheque '.Str::uuid(), 'payment_schedule_id' => $this->schedule,
            'amount' => $amount, 'paid_date' => '2026-12-08', 'method' => 'cheque'], $this->maker)['id'];
    }

    public function clearing(int $enrollment, ?int $payment = null): array
    {
        $s = app(AccountingSalesPosting::class); $payment ??= $this->payment();
        $id = $s->prepare($this->entity, 'clearings', $this->common($enrollment) + ['payment_id' => $payment, 'cleared_on' => '2026-12-08',
            'clearing_reference' => 'SYNTH-'.Str::uuid(), 'evidence_reference' => 'Synthetic manual bank statement evidence, not a provider integration'], $this->maker);
        $journal = $s->approve($this->entity, 'clearings', $id, $this->reviewer); $this->post($journal); return [$id, $journal, $payment];
    }
}
