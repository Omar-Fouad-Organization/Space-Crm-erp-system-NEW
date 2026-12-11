<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/** Explicit new-stream enrollment. No historical auto-import or CRM cash reinterpretation. */
class AccountingSalesPosting
{
    private const TABLES = ['enrollments' => 'accounting_sales_enrollments', 'invoices' => 'accounting_sales_invoices',
        'clearings' => 'accounting_sales_clearings', 'allocations' => 'accounting_sales_allocations'];
    private const FINAL = ['enrollments' => 'approved', 'invoices' => 'issued', 'clearings' => 'confirmed', 'allocations' => 'approved'];

    public function enabled(): bool
    {
        return config('accounting.sales_posting_enabled') && app(AccountingLedger::class)->ready() && Schema::hasTable('accounting_sales_events');
    }

    protected function lock(int $entity, object $actor, string $action): object
    {
        app(AccountingLedger::class)->entity($entity, $actor, $action);
        abort_unless($this->enabled(), 503, 'Sales posting is disabled pending reviewed source enrollment and cutover.');
        $e = DB::table('accounting_entities')->where('id', $entity)->lockForUpdate()->first();
        if ($actor->role !== 'super_admin') {
            abort_unless(DB::table('accounting_entity_memberships')->where('entity_id', $entity)->where('user_id', $actor->id)->lockForUpdate()->first(), 404);
        }
        return $e;
    }

    protected function audit(int $entity, object $actor, string $action, int $id, array $payload = []): void
    {
        DB::table('accounting_audit_events')->insert(['entity_id' => $entity, 'actor_id' => $actor->id, 'action' => $action,
            'record_id' => $id, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }

    protected function scoped($q, object $actor)
    {
        if ($actor->role !== 'super_admin' && ($actor->record_scope ?? 'own') !== 'all' && !app(PermissionPolicy::class)->allows('accounting.view_all', $actor)) {
            $q->whereIn('created_by', app(PermissionPolicy::class)->owners($actor));
        }
        return $q;
    }

    protected function deal(int $id, object $actor): object
    {
        foreach (['deals.view', 'invoices.view', 'payments.view', 'financial.fields.view'] as $permission) { app(PermissionPolicy::class)->authorize($permission, $actor); }
        $d = app(RecordAccess::class)->query('deals', $actor)->where('id', $id)->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first();
        abort_unless($d, 404);
        if ($actor->role !== 'super_admin' && !$actor->all_exhibitions) {
            abort_unless(DB::table('exhibition_user')->where('user_id', $actor->id)->where('exhibition_id', $d->exhibition_id)->exists(), 404);
        }
        return $d;
    }

    protected function contract(object $deal): array
    {
        $keys = ['id', 'client_id', 'exhibition_id', 'type', 'booth_id', 'sponsorship_package_id', 'currency', 'status',
            'amount', 'base_price', 'discount_percentage', 'tax_percentage'];
        return array_intersect_key((array) $deal, array_flip($keys));
    }

    public static function fingerprint(array $data): string
    {
        $canonical = function ($value) use (&$canonical) {
            if (!is_array($value)) { return $value; }
            if (!array_is_list($value)) { ksort($value); }
            return array_map($canonical, $value);
        };
        return hash('sha256', json_encode($canonical($data), JSON_THROW_ON_ERROR));
    }

    protected function digest(array $data): string { return self::fingerprint($data); }

    protected function row(string $kind, int $entity, int $id, object $actor): object
    {
        $r = $this->scoped(DB::table(self::TABLES[$kind])->where('entity_id', $entity), $actor)->where('id', $id)->lockForUpdate()->first();
        abort_unless($r, 404);
        if($kind==='enrollments')app(AccountingSetup::class)->guardDemo('deals',(int)$r->deal_id);
        if($kind==='invoices')app(AccountingSetup::class)->guardDemo('invoices',(int)$r->crm_invoice_id);
        if($kind==='clearings')app(AccountingSetup::class)->guardDemo('payments',(int)$r->payment_id);
        return $r;
    }

    protected function enrollment(int $entity, int $id, object $actor): object
    {
        // Demo exclusions apply to later writes as well as initial enrollment.
        $deal = DB::table('accounting_sales_enrollments')->where('entity_id', $entity)->where('id', $id)->value('deal_id');
        abort_unless($deal, 404); app(AccountingSetup::class)->guardDemo('deals',(int)$deal); $d = $this->deal($deal, $actor);
        $r = $this->row('enrollments', $entity, $id, $actor);
        abort_unless($r->status === 'approved', 422, 'An independently approved source enrollment is required.');
        abort_unless(hash_equals($r->contract_sha256, $this->digest($this->contract($d))), 409, 'Enrolled contract changed; reconcile the source before continuing.');
        app(AccountingCustomerOpening::class)->guard($r);return $r;
    }

    protected function dates(int $entity, array|object $v): void
    {
        $v = (object) $v;
        $period = DB::table('accounting_periods')->where('entity_id', $entity)->where('id', $v->period_id)->lockForUpdate()->first();
        abort_unless($period && $period->status === 'open' && $v->accounting_date >= $period->starts_on && $v->accounting_date <= $period->ends_on, 422, 'An open matching accounting period is required.');
        abort_unless((int) (app(AccountingGovernance::class)->effective('policy', $entity, $v->accounting_date)?->id ?? 0) === (int) $v->policy_id, 422, 'Choose the effective approved policy for this accounting date.');
    }

    private function cleanStart(object $deal): void
    {
        abort_unless($deal->status === 'closed_won' && $deal->currency === 'EGP', 422, 'This initial source stream supports closed-won EGP contracts only.');
        $schedules = DB::table('payment_schedules')->where('deal_id', $deal->id)->select('id');
        abort_if(DB::table('payments')->whereIn('payment_schedule_id', $schedules)->exists()
            || DB::table('workflow_requests')->where('deal_id', $deal->id)->whereIn('kind', ['refund', 'receipt_reversal', 'credit_note', 'discount', 'payment_terms', 'commission_rate'])->whereIn('status', ['pending', 'approved'])->exists(),
            422, 'Existing receipts or financial adjustments require the separate reviewed historical cutover importer; they are never automatically enrolled.');
    }

    private function mappings(int $entity, array|object $v): void
    {
        $v = (object) $v; $ids = [];
        foreach (['receivable' => ['asset', 'customer'], 'liability' => ['liability', 'customer'], 'bank' => ['asset', null], 'tax' => ['liability', null]] as $key => [$type, $control]) {
            $id = $v->{$key.'_account_id'}; $a = DB::table('accounting_accounts')->where('entity_id', $entity)->where('id', $id)->lockForUpdate()->first();
            abort_unless($a && $a->posting && $a->type === $type && $a->control_ledger === $control
                && $a->normal_balance === ($type === 'asset' ? 'debit' : 'credit'), 422, 'Review the receivable, customer liability, bank and tax control mappings.');
            $ids[] = (int) $id;
        }
        abort_unless(count(array_unique($ids)) === 4, 422, 'Sales control mappings must be distinct.');
    }

    public function prepare(int $entity, string $kind, array $input, object $actor): int
    {
        if (in_array($kind, AccountingSalesAdjustments::KINDS, true)) { return app(AccountingSalesAdjustments::class)->prepareAdjustment($entity, $kind, $input, $actor); }
        abort_unless(isset(self::TABLES[$kind]), 422);
        app(AccountingLedger::class)->entity($entity, $actor, 'prepare');
        app(PermissionPolicy::class)->authorize($kind === 'enrollments' ? 'accounting.configure' : 'accounting.sales_prepare', $actor);
        $rules = ['command_key' => 'required|uuid', 'reason' => 'required|string|min:8|max:2000'];
        if ($kind === 'enrollments') {
            $rules += ['deal_id' => 'required|integer', 'starts_on' => 'required|date_format:Y-m-d', 'opening_reference' => 'required|string|min:8|max:255'];
            foreach (['receivable', 'liability', 'bank', 'tax'] as $a) { $rules[$a.'_account_id'] = 'required|integer'; }
        } else {
            $rules += ['enrollment_id' => 'required|integer', 'period_id' => 'required|integer', 'policy_id' => 'required|integer',
                'document_date' => 'required|date_format:Y-m-d', 'accounting_date' => 'required|date_format:Y-m-d|after_or_equal:document_date'];
            if ($kind === 'invoices') { $rules += ['crm_invoice_id' => 'required|integer', 'tax_version_id' => 'required|integer']; }
            if ($kind === 'clearings') { $rules += ['payment_id' => 'required|integer', 'cleared_on' => 'required|date_format:Y-m-d',
                'clearing_reference' => 'required|string|min:8|max:191', 'evidence_reference' => 'required|string|min:12|max:4000']; }
            if ($kind === 'allocations') { $rules += ['invoice_id' => 'required|integer', 'clearing_id' => 'required|integer', 'amount' => 'required|string']; }
        }
        abort_if(array_diff(array_keys($input), array_keys($rules)), 422, 'Unsupported sales source fields.');
        $v = Validator::make($input, $rules)->validate(); $hash = $this->digest(['actor' => $actor->id, 'request' => $v]);
        return DB::transaction(function () use ($entity, $kind, $v, $hash, $actor) {
            $e = $this->lock($entity, $actor, 'prepare');
            $prior = DB::table(self::TABLES[$kind])->where('entity_id', $entity)->where('command_key', $v['command_key'])->lockForUpdate()->first();
            if ($prior) { abort_unless(hash_equals($prior->request_sha256, $hash), 409, 'Command key already used for another source request.'); return $prior->id; }
            $data = $v;
            if ($kind === 'enrollments') {
                app(AccountingSetup::class)->guardDemo('deals',(int)$v['deal_id']);
                $d = $this->deal($v['deal_id'], $actor); $this->cleanStart($d); $this->mappings($entity, $v);
                abort_if(DB::table(self::TABLES[$kind])->where('deal_id', $d->id)->where('status', 'approved')->lockForUpdate()->first(), 409, 'This deal already has an authoritative entity enrollment.');
                abort_unless($e->cutover_date && $e->cutover_approved_at && $v['starts_on'] >= $e->cutover_date, 503, 'An approved reconciled entity cutover is required before source enrollment.');
                $data += ['client_id' => $d->client_id, 'exhibition_id' => $d->exhibition_id, 'contract_sha256' => $this->digest($this->contract($d)),
                    'contract_snapshot' => json_encode($this->contract($d), JSON_THROW_ON_ERROR)];
            } else {
                $en = $this->enrollment($entity, $v['enrollment_id'], $actor);app(AccountingPostInvoicePrices::class)->guardMutation($en->id,$kind); $this->dates($entity, $v);
                abort_unless($v['accounting_date'] >= $en->starts_on, 422, 'The accounting date precedes enrollment.');
                if ($kind === 'invoices') {
                    abort_if(app(AccountingCustomerOpening::class)->adoption($en->id),422,'The original historical invoice is already represented; a new whole-contract invoice would duplicate it.');
                    app(AccountingSetup::class)->guardDemo('invoices',(int)$v['crm_invoice_id']);
                    $ref = DB::table('invoices')->where('deal_id', $en->deal_id)->where('id', $v['crm_invoice_id'])->lockForUpdate()->first();
                    abort_unless($ref, 422, 'Choose an existing invoice reference for this enrolled deal.');
                    $d = $this->deal($en->deal_id, $actor); $terms = CommissionMath::terms($d);
                    $tax = DB::table('accounting_tax_code_versions')->where('entity_id', $entity)->where('id', $v['tax_version_id'])->first();
                    abort_unless($tax && (int) (app(AccountingGovernance::class)->effective('tax', $entity, $v['document_date'], $tax->code)?->id ?? 0) === (int) $tax->id
                        && \Brick\Math\BigDecimal::of($tax->rate)->isEqualTo($d->tax_percentage ?? '0'), 422, 'Use the effective approved tax version matching the negotiated contract rate.');
                    $client = DB::table('clients')->find($en->client_id);
                    $data += ['number' => 'AI-'.$e->code.'-'.$v['command_key'], 'due_date' => $ref->due_date,
                        'net_minor' => $terms['net'], 'vat_minor' => $terms['vat'], 'gross_minor' => $terms['gross'],
                        'billing_snapshot' => json_encode(['client' => ['id' => $client->id, 'name' => $client->name, 'address' => $client->address],
                            'contract' => $this->contract($d), 'crm_invoice_reference' => $ref->name, 'tax_code' => (array) $tax,
                            'tax_point' => 'invoice', 'fiscal_submission' => 'not_submitted'], JSON_THROW_ON_ERROR)];
                } elseif ($kind === 'clearings') {
                    app(AccountingSetup::class)->guardDemo('payments',(int)$v['payment_id']);
                    $payment = DB::table('payments')->where('id', $v['payment_id'])->whereIn('payment_schedule_id', DB::table('payment_schedules')->where('deal_id', $en->deal_id)->select('id'))->lockForUpdate()->first();
                    abort_unless($payment && $v['cleared_on'] <= now('Africa/Cairo')->toDateString() && $v['cleared_on'] >= $payment->paid_date
                        && $v['accounting_date'] >= $v['cleared_on'] && $payment->paid_date >= $en->starts_on, 422, 'Clearing must identify an enrolled recorded payment and an actual nonfuture clearing date.');
                    $data += ['gross_minor' => CommissionMath::cents((string) $payment->amount), 'receipt_snapshot' => json_encode((array) $payment, JSON_THROW_ON_ERROR)];
                    $this->clearingLimits($entity, $en, (object) $data, $actor);
                } else {
                    $data['gross_minor'] = AccountingLedger::minor($data['amount']); unset($data['amount']);
                    abort_unless($data['gross_minor'] > 0, 422, 'Allocation must be positive.');
                    $this->allocationLimits($entity, $en, (object) $data, $actor);
                }
            }
            $id = DB::table(self::TABLES[$kind])->insertGetId(['entity_id' => $entity, ...$data, 'request_sha256' => $hash, 'created_by' => $actor->id, 'created_at' => now()]);
            $this->audit($entity, $actor, 'sales.'.$kind.'.prepared', $id); return $id;
        });
    }

    protected function postedSource(string $kind, int $id): bool
    {
        $historical=app(AccountingCustomerOpening::class)->journal($kind,$id);if($historical!==null)return DB::table('accounting_journals')->where('id',$historical)->where('status','posted')->when(DB::transactionLevel()>0,fn($q)=>$q->lockForUpdate())->exists();
        return DB::table('accounting_sales_events as e')->join('accounting_journals as j', 'j.id', '=', 'e.journal_id')
            ->where('e.kind', $kind)->where('e.source_id', $id)->where('j.status', 'posted')->exists();
    }

    private function clearingLimits(int $entity, object $en, object $c, object $actor): void
    {
        app(AccountingDebitNotes::class)->guardCash($en->deal_id,$c->cleared_on);
        $invoice = $this->scoped(DB::table('accounting_sales_invoices')->where('entity_id', $entity)->where('enrollment_id', $en->id)->where('status', 'issued'), $actor)->lockForUpdate()->first();
        abort_unless($invoice && $this->postedSource('invoice', $invoice->id) && $c->accounting_date >= $invoice->accounting_date, 422, 'This first stream clears funds only after its issued invoice is posted.');
        $confirmed = DB::table('accounting_sales_clearings')->where('enrollment_id', $en->id)->where('status', 'confirmed')->lockForUpdate()->get();
        abort_if($confirmed->contains('payment_id', $c->payment_id), 409, 'This recorded payment is already cleared.');
        abort_unless($c->gross_minor > 0 && $confirmed->sum('gross_minor') - app(AccountingSalesAdjustments::class)->postedRefunds($en->id) + $c->gross_minor <= $invoice->gross_minor + app(AccountingDebitNotes::class)->additions($en->id)['gross'] - app(AccountingSalesAdjustments::class)->reservedCredits($en->id), 422, 'Cleared funds exceed the issued contract; overpayments require a separately reviewed stream.');
    }

    private function allocationLimits(int $entity, object $en, object $a, object $actor): void
    {
        $invoice = $this->row('invoices', $entity, $a->invoice_id, $actor); $receipt = $this->row('clearings', $entity, $a->clearing_id, $actor);
        abort_unless((int) $invoice->enrollment_id === (int) $en->id && (int) $receipt->enrollment_id === (int) $en->id
            && $invoice->status === 'issued' && $receipt->status === 'confirmed' && $this->postedSource('invoice', $invoice->id)
            && $this->postedSource('clearing', $receipt->id) && $a->accounting_date >= max($invoice->accounting_date, $receipt->accounting_date), 422, 'Allocate posted sources for the same enrollment, client, exhibition and currency.');
        $reserved = DB::table('accounting_sales_allocations')->where('enrollment_id', $en->id)->where('status', 'approved')->lockForUpdate()->get();
        abort_unless($reserved->where('invoice_id', $invoice->id)->sum('gross_minor') + $a->gross_minor <= $invoice->gross_minor + app(AccountingDebitNotes::class)->additions($en->id)['gross'] - app(AccountingSalesAdjustments::class)->reservedCreditAr($en->id) + app(AccountingChargebacks::class)->released('invoice_id',$invoice->id)
            && $reserved->where('clearing_id', $receipt->id)->sum('gross_minor') + $a->gross_minor <= $receipt->gross_minor + app(AccountingSalesAdjustments::class)->releasedAdvance($receipt->id) + app(AccountingChargebacks::class)->released('clearing_id',$receipt->id) - app(AccountingSalesAdjustments::class)->reservedRefunds($receipt->id), 422, 'Allocation exceeds the unallocated receipt or outstanding invoice. Approved pending postings also reserve their allocation.');
    }

    public function approve(int $entity, string $kind, int $id, object $actor): int
    {
        if (in_array($kind, AccountingSalesAdjustments::KINDS, true)) { return app(AccountingSalesAdjustments::class)->approveAdjustment($entity, $kind, $id, $actor); }
        abort_unless(isset(self::TABLES[$kind]), 422);
        return DB::transaction(function () use ($entity, $kind, $id, $actor) {
            $e = $this->lock($entity, $actor, $kind === 'enrollments' ? 'policy_approve' : 'sales_approve');
            if ($kind === 'enrollments') {
                $candidateDeal = DB::table('accounting_sales_enrollments')->where('entity_id', $entity)->where('id', $id)->value('deal_id');
                abort_unless($candidateDeal, 404); $this->deal($candidateDeal, $actor);
            }
            $r = $this->row($kind, $entity, $id, $actor);
            abort_unless((int) $r->created_by !== (int) $actor->id, 422, 'A different authorized reviewer is required.');
            if ($r->status === self::FINAL[$kind]) {
                return $kind === 'enrollments' ? $r->id : (DB::table('accounting_sales_events')->where('kind', rtrim($kind, 's'))->where('source_id', $id)->value('journal_id')??app(AccountingCustomerOpening::class)->journal(rtrim($kind,'s'),$id));
            }
            abort_unless($r->status === 'draft', 409);
            if ($kind === 'enrollments') {
                abort_unless((int) $e->finance_owner_id === (int) $actor->id, 403, 'The designated finance owner approves source mappings and invoice tax point.');
                $d = $this->deal($r->deal_id, $actor); $this->cleanStart($d); $this->mappings($entity, $r);
                abort_unless(hash_equals($r->contract_sha256, $this->digest($this->contract($d))), 409, 'Source contract changed; prepare a new enrollment.');
                abort_if(DB::table('accounting_sales_enrollments')->where('deal_id', $r->deal_id)->where('status', 'approved')->lockForUpdate()->first(), 409, 'Another enrollment already owns this deal.');
                abort_unless($e->cutover_date && $e->cutover_approved_at && $r->starts_on >= $e->cutover_date, 503, 'Cutover approval is required.');
            } else {
                $en = $this->enrollment($entity, $r->enrollment_id, $actor);app(AccountingPostInvoicePrices::class)->guardMutation($en->id,$kind,$id); $this->dates($entity, $r);
                if ($kind === 'invoices') {
                    abort_if(app(AccountingCustomerOpening::class)->adoption($en->id),422,'The original historical invoice is already represented; a new whole-contract invoice would duplicate it.');
                    abort_unless($r->document_date <= now('Africa/Cairo')->toDateString(), 422, 'A future-dated draft cannot be issued before its document date.');
                    abort_if(DB::table('accounting_sales_invoices')->where('enrollment_id', $en->id)->where('status', 'issued')->lockForUpdate()->first(), 409, 'A whole-contract invoice has already been issued.');
                    $snapshot = json_decode($r->billing_snapshot, true, flags: JSON_THROW_ON_ERROR);
                    abort_unless((int) (app(AccountingGovernance::class)->effective('tax', $entity, $r->document_date, $snapshot['tax_code']['code'])?->id ?? 0) === (int) $r->tax_version_id, 422, 'Tax version changed before issue; prepare a new invoice snapshot.');
                } elseif ($kind === 'clearings') {
                    $payment = DB::table('payments')->where('id', $r->payment_id)->lockForUpdate()->first();
                    abort_unless($payment && $this->digest((array) $payment) === $this->digest(json_decode($r->receipt_snapshot, true)), 409, 'Recorded receipt changed before clearing confirmation.');
                    $this->clearingLimits($entity, $en, $r, $actor);
                } else { $this->allocationLimits($entity, $en, $r, $actor); }
            }
            DB::table(self::TABLES[$kind])->where('id', $id)->update(['status' => self::FINAL[$kind], 'approved_by' => $actor->id, 'approved_at' => now()]);
            $this->audit($entity, $actor, 'sales.'.$kind.'.'.self::FINAL[$kind], $id, ['manual_review' => true, 'automatic_bank_verification' => false]);
            if ($kind === 'enrollments') { return $id; }
            $eventKind = rtrim($kind, 's'); $payload = $this->journalPayload($entity, $eventKind, $r, $en);
            $event = DB::table('accounting_sales_events')->insertGetId(['entity_id' => $entity, 'enrollment_id' => $en->id,
                'kind' => $eventKind, 'source_id' => $id, 'journal_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'payload_sha256' => $this->digest($payload), 'created_by' => $r->created_by, 'created_at' => now()]);
            return app(AccountingLedger::class)->draft($entity, $payload, User::findOrFail($r->created_by), $event);
        });
    }

    private function journalPayload(int $entity, string $kind, object $r, object $en): array
    {
        $line = fn ($account, $debit, $credit) => ['account_id' => (int) $account, 'debit' => CommissionMath::money((int) $debit), 'credit' => CommissionMath::money((int) $credit)];
        $lines = match ($kind) {
            'invoice' => [$line($en->receivable_account_id, $r->gross_minor, 0), $line($en->liability_account_id, 0, $r->net_minor)],
            'clearing' => [$line($en->bank_account_id, $r->gross_minor, 0), $line($en->liability_account_id, 0, $r->gross_minor)],
            'allocation' => [$line($en->liability_account_id, $r->gross_minor, 0), $line($en->receivable_account_id, 0, $r->gross_minor)],
        };
        if ($kind === 'invoice' && $r->vat_minor > 0) { $lines[] = $line($en->tax_account_id, 0, $r->vat_minor); }
        return ['command_key' => $r->command_key, 'period_id' => (int) $r->period_id, 'policy_id' => (int) $r->policy_id,
            'document_date' => $r->document_date, 'accounting_date' => $r->accounting_date, 'exhibition_id' => (int) $en->exhibition_id,
            'source_reference' => 'Sales '.$kind.' #'.$r->id, 'description' => 'Approved sales '.$kind.': '.$r->reason, 'lines' => $lines];
    }

    public function beforePost(object $journal, object $actor): void
    {
        abort_unless($this->enabled(), 503, 'Enrolled sales posting dependency is disabled; source journals cannot fall back to manual posting.');
        $event = DB::table('accounting_sales_events')->where('entity_id', $journal->entity_id)->where('journal_id', $journal->id)->lockForUpdate()->first();
        abort_unless($event && $journal->source_type === 'sales_'.$event->kind, 422, 'A bound immutable sales event is required.');
        if($event->kind==='credit_note')app(AccountingRecognition::class)->guardSales($journal->entity_id,$event->enrollment_id);app(AccountingPostInvoicePrices::class)->guardMutation($event->enrollment_id,$event->kind,$event->source_id);app(AccountingPostInvoicePrices::class)->authorizePricePost($journal);
        if (in_array($event->kind, AccountingSalesAdjustments::EVENTS, true)) { app(AccountingSalesAdjustments::class)->beforeAdjustmentPost($journal, $event, $actor); return; }
        $en = $this->enrollment($journal->entity_id, $event->enrollment_id, $actor);
        $kind = $event->kind.'s'; $r = DB::table(self::TABLES[$kind])->where('id', $event->source_id)->where('entity_id', $journal->entity_id)->lockForUpdate()->first();
        abort_unless($r && $r->status === self::FINAL[$kind], 422, 'The authoritative source is not approved.');
        $expected = $this->journalPayload($journal->entity_id, $event->kind, $r, $en);
        abort_unless(hash_equals($event->payload_sha256, $this->digest($expected)), 409, 'Sales payload no longer matches its authoritative snapshot.');
        foreach (['period_id', 'policy_id', 'document_date', 'accounting_date', 'exhibition_id', 'source_reference', 'description'] as $key) {
            abort_unless((string) $journal->$key === (string) $expected[$key], 409, 'Sales journal header does not match its source.');
        }
        $lines = DB::table('accounting_journal_lines')->where('journal_id', $journal->id)->orderBy('line_number')->lockForUpdate()->get();
        abort_unless($lines->count() === count($expected['lines']), 409);
        foreach ($lines as $index => $l) {
            $want = $expected['lines'][$index];
            abort_unless((int) $l->account_id === $want['account_id'] && (int) $l->debit_minor === AccountingLedger::minor($want['debit'])
                && (int) $l->credit_minor === AccountingLedger::minor($want['credit']), 409, 'Sales journal lines do not match their source.');
            if (DB::table('accounting_accounts')->where('id', $l->account_id)->value('control_ledger') === 'customer') {
                DB::table('accounting_customer_entries')->insert(['entity_id' => $journal->entity_id, 'event_id' => $event->id, 'journal_id' => $journal->id,
                    'journal_line_id' => $l->id, 'account_id' => $l->account_id, 'client_id' => $en->client_id, 'exhibition_id' => $en->exhibition_id,
                    'debit_minor' => $l->debit_minor, 'credit_minor' => $l->credit_minor, 'created_at' => now()]);
            }
        }
    }

    public function overview(int $entity, int $deal, object $actor): array
    {
        app(AccountingLedger::class)->entity($entity, $actor); $this->deal($deal, $actor);
        if (!Schema::hasTable('accounting_sales_events')) { return ['enabled' => false]; }
        $en = $this->scoped(DB::table('accounting_sales_enrollments')->where('entity_id', $entity)->where('deal_id', $deal), $actor)->orderByDesc('id')->get();
        $historical=$en->contains(fn($r)=>app(AccountingCustomerOpening::class)->adoption($r->id)!==null);
        $joint=$en->contains(fn($r)=>app(AccountingJointOpening::class)->enrollment($r->id)!==null);$adjusted=$en->contains(fn($r)=>!app(AccountingOpeningAdjustments::class)->writable($r->id));$amended=$en->contains(fn($r)=>!app(AccountingDebitNotes::class)->writable($r->id)||!app(AccountingProspectivePolicies::class)->enrollmentWritable($r->id)||!app(AccountingPostInvoicePrices::class)->writable($r->id));$write=!$amended&&!$adjusted&&$this->enabled()&&(!$historical||app(AccountingCustomerOpening::class)->available())&&(!$joint||app(AccountingJointOpening::class)->enabled());
        $result = ['historical_customer'=>$historical,'enabled' => true, 'write_enabled' => $write, 'gl_posting_enabled' => (bool) config('accounting.posting_enabled'), 'enrollments' => $en];
        foreach (['invoices', 'clearings', 'allocations'] as $kind) {
            $result[$kind] = $this->scoped(DB::table(self::TABLES[$kind])->where('entity_id', $entity)->whereIn('enrollment_id', $en->pluck('id')), $actor)->orderByDesc('id')->get();
        }
        $events = DB::table('accounting_sales_events as e')->leftJoin('accounting_journals as j', 'j.id', '=', 'e.journal_id')
            ->whereIn('e.enrollment_id', $en->pluck('id'))->get(['e.*', 'j.status as journal_status']);
        $events=$events->concat(app(AccountingCustomerOpening::class)->events($en->pluck('id')->all()));
        $allocations = DB::table('accounting_sales_allocations')->whereIn('enrollment_id', $en->pluck('id'))->where('status', 'approved')->get();
        foreach (['invoices' => 'invoice', 'clearings' => 'clearing', 'allocations' => 'allocation'] as $kind => $eventKind) {
            foreach ($result[$kind] as $r) {
                $event = $events->first(fn ($e) => $e->kind === $eventKind && (int) $e->source_id === (int) $r->id);
                $r->historical_opening=(bool)($event?->historical_opening??false);
                $r->journal_id = $event?->journal_id;
                $r->journal_status = $event?->journal_status;
                if (in_array($kind, ['invoices', 'clearings'], true) && $r->journal_status === 'posted') {
                    $field = $kind === 'invoices' ? 'invoice_id' : 'clearing_id'; $reserved = 0; $posted = 0;
                    foreach ($allocations->where($field, $r->id) as $a) {
                        $reserved += (int) $a->gross_minor;
                        if ($events->contains(fn ($e) => $e->kind === 'allocation' && (int) $e->source_id === (int) $a->id && $e->journal_status === 'posted')) { $posted += (int) $a->gross_minor; }
                    }
                    $adjustments = app(AccountingSalesAdjustments::class);
                    $creditAr = $kind === 'invoices' ? $adjustments->postedCreditAr($r->enrollment_id) : 0;
                    $release = $kind === 'clearings' ? $adjustments->releasedAdvance($r->id) : 0;
                    $refund = $kind === 'clearings' ? $adjustments->executedForClearing($r->id) : 0;
                    $reservedRefund = $kind === 'clearings' ? $adjustments->reservedRefunds($r->id) : 0;
                    $reopened=app(AccountingChargebacks::class)->released($kind==='invoices'?'invoice_id':'clearing_id',$r->id);
                    $supplement=$kind==='invoices'?app(AccountingDebitNotes::class)->additions($r->enrollment_id)['gross']:0;
                    $r->supplementary_gross_minor=$supplement;
                    $r->remaining_minor = $supplement + $reopened + (int) $r->gross_minor - $posted - $creditAr + $release - $refund;
                    $r->available_minor = $supplement + $reopened + (int) $r->gross_minor - $reserved - ($kind === 'invoices' ? $adjustments->reservedCreditAr($r->enrollment_id) : 0) + $release - $reservedRefund;
                }
            }
        }
        $result += app(AccountingSalesAdjustments::class)->adjustmentOverview($entity, $en, $actor);
        $result += app(AccountingSourceAmendments::class)->overview($entity, $deal, $actor);
        if(!$write){$result['adjustments_enabled']=false;$result['chargebacks_enabled']=false;$result['source_amendments_enabled']=false;}
        return $result + ['basis' => 'Issued accounting invoices are not ETA-submitted fiscal documents. Clearing is an independently reviewed manual attestation, not an automated bank confirmation.'];
    }

    public function guardLegacy(string $resource, ?int $id, array $input = [], bool $delete = false): void
    {
        if (!in_array($resource, ['deals', 'payment_schedules', 'payments', 'invoices'], true) || !Schema::hasTable('accounting_sales_enrollments')) { return; }
        $old = $id ? DB::table($resource)->find($id) : null;
        $deals = [];
        if ($resource === 'deals') { if ($id) { $deals[] = $id; } }
        elseif ($resource === 'payments') {
            foreach (array_filter([$old?->payment_schedule_id, $input['payment_schedule_id'] ?? null]) as $schedule) {
                $deals[] = DB::table('payment_schedules')->where('id', $schedule)->value('deal_id');
            }
        } else { $deals = [$old?->deal_id, $input['deal_id'] ?? null]; }
        $deals = array_unique(array_filter($deals)); sort($deals);
        foreach ($deals as $deal) {
            $d = DB::table('deals')->where('id', $deal)->lockForUpdate()->first();
            $en = DB::table('accounting_sales_enrollments')->where('deal_id', $deal)->where('status', 'approved')->lockForUpdate()->first();
            if (!$en) { continue; }
            app(AccountingCustomerOpening::class)->guard($en);$historical=app(AccountingCustomerOpening::class)->adoption($en->id);
            if($historical){if($resource==='payments'&&!$old)abort_unless(isset($input['paid_date'])&&$input['paid_date']>=$en->starts_on,422,'New historical-stream receipts cannot be backdated before cutover.');if($resource==='deals')foreach(['commission_percentage','salesperson_id']as$field)if(array_key_exists($field,$input))abort_unless((string)$input[$field]===(string)$d->$field||($field==='commission_percentage'&&is_numeric($input[$field])&&\Brick\Math\BigDecimal::of((string)$input[$field])->isEqualTo((string)$d->$field)),422,'Historical commission attribution needs a separately reviewed continuity path.');}
            abort_unless($this->enabled(), 503, 'This enrolled financial source is frozen while its sales-posting dependency is unavailable.');
            abort_if($delete, 422, 'Enrolled financial sources are retained; use a reviewed source amendment.');
            if($resource==='payments'&&!$old&&isset($input['paid_date']))app(AccountingProspectivePolicies::class)->guardDate((int)$deal,$input['paid_date']);
            if ($resource === 'deals') {
                $profile = Schema::hasTable('accounting_sales_commission_profiles') ? DB::table('accounting_sales_commission_profiles')->where('enrollment_id', $en->id)->where('status', 'approved')->first() : null;
                if ($profile) {
                    foreach (['commission_percentage', 'salesperson_id'] as $field) {
                        if (array_key_exists($field, $input)) {
                            $same = $field === 'commission_percentage' ? is_numeric($input[$field]) && \Brick\Math\BigDecimal::of((string) $input[$field])->isEqualTo((string) $d->$field) : (string) $input[$field] === (string) $d->$field;
                            abort_unless($same, 422, 'Source commission attribution and rate require a reviewed prospective amendment.');
                        }
                    }
                }
                foreach (array_keys($this->contract($d)) as $field) {
                    if ($field === 'id' || !array_key_exists($field, $input)) { continue; }
                    $a = $input[$field]; $b = $d->$field;
                    $same = in_array($field, ['amount', 'base_price', 'discount_percentage', 'tax_percentage'], true) && $a !== null && $b !== null
                        ? \Brick\Math\BigDecimal::of((string) $a)->isEqualTo((string) $b) : (string) $a === (string) ($b ?? '');
                    abort_unless($same, 422, 'Enrolled contract terms require a versioned accounting amendment; existing issued snapshots cannot be rewritten.');
                }
            } elseif ($old) {
                abort(422, 'Existing enrolled invoice references, receipts and schedules require a reviewed source amendment. New schedules and pending receipts remain available.');
            }
        }
    }

    public function guardAdjustment(int $deal, string $kind): void
    {
        if ($kind === 'commission_recovery' && Schema::hasTable('accounting_sales_commission_profiles')) {
            $en = DB::table('accounting_sales_enrollments')->where('deal_id', $deal)->where('status', 'approved')->lockForUpdate()->first();
            abort_if($en && DB::table('accounting_sales_commission_profiles')->where('enrollment_id', $en->id)->where('status', 'approved')->lockForUpdate()->first(), 422, 'Use the existing independently reviewed receipt-lot commission recovery; legacy recovery cannot bypass the source GL mirror.');
        }
        if (!in_array($kind, ['refund', 'receipt_reversal', 'credit_note', 'discount', 'payment_terms'], true) || !Schema::hasTable('accounting_sales_enrollments')) { return; }
        abort_if(DB::table('accounting_sales_enrollments')->where('deal_id', $deal)->where('status', 'approved')->lockForUpdate()->first(),
            422, 'This enrolled source requires the reconciled credit/refund/amendment workflow; legacy approval cannot rewrite its accounting state.');
    }
}
