<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class AccountingSalesAdjustments extends AccountingSalesPosting
{
    public const KINDS = ['debit_notes', 'chargebacks', 'credit_notes', 'refund_authorizations', 'refunds', 'commission_profiles', 'commission_posts'];
    public const EVENTS = ['debit_note', 'chargeback', 'credit_note', 'refund_authorization', 'refund', 'commission_post'];
    private const TABLES = ['debit_notes'=>'accounting_sales_debit_notes', 'chargebacks'=>'accounting_sales_chargebacks', 'credit_notes' => 'accounting_sales_credit_notes', 'refund_authorizations' => 'accounting_refund_authorizations',
        'refunds' => 'accounting_sales_refunds', 'commission_profiles' => 'accounting_sales_commission_profiles', 'commission_posts' => 'accounting_commission_posts'];
    private const FINAL = ['debit_notes'=>'issued', 'chargebacks'=>'confirmed', 'credit_notes' => 'issued', 'refund_authorizations' => 'approved', 'refunds' => 'confirmed', 'commission_profiles' => 'approved', 'commission_posts' => 'approved'];
    private const EVENT = ['debit_notes'=>'debit_note', 'chargebacks'=>'chargeback', 'credit_notes' => 'credit_note', 'refund_authorizations' => 'refund_authorization', 'refunds' => 'refund', 'commission_posts' => 'commission_post'];

    public function adjustmentsEnabled(): bool { return $this->enabled() && config('accounting.sales_adjustments_enabled') && Schema::hasTable('accounting_sales_credit_notes'); }

    private function records(string $kind, int $enrollment, bool $posted = false)
    {
        if (!Schema::hasTable(self::TABLES[$kind])) { return collect(); }
        $rows = DB::table(self::TABLES[$kind])->where('enrollment_id', $enrollment)->where('status', self::FINAL[$kind])
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get();
        return $posted ? $rows->filter(fn ($r) => $this->postedJournal($r->journal_id)) : $rows;
    }

    private function postedJournal(?int $journal): bool
    {
        return $journal !== null && DB::table('accounting_outbox')->where('journal_id', $journal)
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first() !== null;
    }

    public function postedCredits(int $enrollment): int { return (int) $this->records('credit_notes', $enrollment, true)->sum('gross_minor'); }
    public function reservedCredits(int $enrollment): int { return (int) $this->records('credit_notes', $enrollment)->sum('gross_minor'); }
    public function postedRefunds(int $enrollment): int { return (int) $this->records('refunds', $enrollment, true)->sum('gross_minor') + app(AccountingChargebacks::class)->total($enrollment,true); }
    public function postedCreditAr(int $enrollment): int { return (int) $this->records('credit_notes', $enrollment, true)->sum('to_ar_minor'); }
    public function executedForClearing(int $clearing): int
    {
        if (!Schema::hasTable('accounting_sales_refunds')) { return 0; }
        $ids = DB::table('accounting_refund_authorizations')->where('clearing_id', $clearing)->pluck('id');
        return (int) DB::table('accounting_sales_refunds')->whereIn('authorization_id', $ids)->where('status', 'confirmed')->get()
            ->filter(fn ($r) => $this->postedJournal($r->journal_id))->sum('gross_minor') + app(AccountingChargebacks::class)->total((int)DB::table('accounting_sales_clearings')->where('id',$clearing)->value('enrollment_id'),true,$clearing);
    }

    /** Derived CRM presentation only. Original schedules and receipts are never rewritten. */
    public function projection(int $deal): ?array
    {
        $batch = FinancialSnapshot::get();
        if (FinancialSnapshot::reading() && isset($batch['deals'][$deal]) && array_key_exists($deal, $batch['source_projections'] ?? [])) { return $batch['source_projections'][$deal]; }
        $cacheable = DB::transactionLevel() === 0 && request()->route() !== null;
        $key = 'accounting.sales_projection.'.$deal;
        if ($cacheable && request()->attributes->has($key)) { return request()->attributes->get($key); }
        if (!Schema::hasTable('accounting_sales_credit_notes')) { return null; }
        $en = DB::table('accounting_sales_enrollments')->where('deal_id', $deal)->where('status', 'approved')
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first();
        if (!$en) { if ($cacheable) { request()->attributes->set($key, null); } return null; }
        $credits = $this->postedCredits($en->id); $refunds = $this->postedRefunds($en->id);
        $schedules = DB::table('payment_schedules')->where('deal_id', $deal)->orderBy('due_date')->orderBy('id')->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get();
        $originalCredits=app(AccountingOpeningAdjustments::class)->scheduleCredits([$en->id]);$scheduleCredits=AccountingOpeningAdjustments::distributeCredits($schedules,$credits,$originalCredits[$en->id]??[]);$scheduleRefunds = [];
        // Whole-contract credit is applied oldest due first for the schedule projection.

        foreach ($this->records('refunds', $en->id, true) as $r) {
            $auth = DB::table('accounting_refund_authorizations')->find($r->authorization_id);
            $clearing = DB::table('accounting_sales_clearings')->find($auth->clearing_id);
            $schedule = DB::table('payments')->where('id', $clearing->payment_id)->value('payment_schedule_id');
            $scheduleRefunds[$schedule] = ($scheduleRefunds[$schedule] ?? 0) + $r->gross_minor;
        }
        if(Schema::hasTable('accounting_sales_chargebacks')){foreach(DB::table('accounting_sales_chargebacks')->where('enrollment_id',$en->id)->where('status','confirmed')->when(DB::transactionLevel()>0,fn($q)=>$q->lockForUpdate())->get()as$r){if(!$this->postedJournal($r->journal_id))continue;$payment=DB::table('accounting_sales_clearings')->where('id',$r->clearing_id)->value('payment_id');$schedule=DB::table('payments')->where('id',$payment)->value('payment_schedule_id');$scheduleRefunds[$schedule]=($scheduleRefunds[$schedule]??0)+$r->gross_minor;}}
        $gross = DB::table('payments')->whereIn('payment_schedule_id', $schedules->pluck('id'))->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get()->sum(fn ($r) => CommissionMath::cents($r->amount));
        $result = compact('credits', 'refunds', 'gross', 'scheduleCredits', 'scheduleRefunds');
        if ($cacheable) { request()->attributes->set($key, $result); } return $result;
    }
    public function reservedCreditAr(int $enrollment): int { return (int) $this->records('credit_notes', $enrollment)->sum('to_ar_minor'); }
    public function reservedRefunds(int $clearing): int
    {
        if (!Schema::hasTable('accounting_refund_authorizations')) { return 0; }
        return (int) DB::table('accounting_refund_authorizations')->where('clearing_id', $clearing)->where('status', 'approved')
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get()->sum('gross_minor') + app(AccountingChargebacks::class)->total((int)DB::table('accounting_sales_clearings')->where('id',$clearing)->value('enrollment_id'),false,$clearing);
    }

    public function releasedAdvance(int $clearing): int
    {
        if (!Schema::hasTable('accounting_credit_releases')) { return 0; }
        $rows = DB::table('accounting_credit_releases as r')->join('accounting_sales_credit_notes as c', 'c.id', '=', 'r.credit_note_id')
            ->where('r.clearing_id', $clearing)->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get(['r.gross_minor', 'c.journal_id']);
        return (int) $rows->filter(fn ($r) => $this->postedJournal($r->journal_id))->sum('gross_minor');
    }

    private function adjustmentRow(string $kind, int $entity, int $id, object $actor): object
    {
        $r = $this->scoped(DB::table(self::TABLES[$kind])->where('entity_id', $entity), $actor)->where('id', $id)->lockForUpdate()->first();
        abort_unless($r, 404); return $r;
    }

    private function commissionAccess(object $en, object $actor): void
    {
        $access = app(CommissionAccess::class); $access->permission('view', $actor);
        abort_unless($access->commissions($actor)->where('deal_id', $en->deal_id)->exists(), 404);
    }

    private function commissionAuthority(object $en): void
    {
        $profile = DB::table('accounting_sales_commission_profiles')->where('enrollment_id', $en->id)->where('status', 'approved')->lockForUpdate()->first();
        $account = $profile ? DB::table('commission_accounts')->where('id', $profile->commission_account_id)->lockForUpdate()->first() : null;
        abort_unless($account && $account->recognition_mode === 'cleared_sales', 503, 'The reviewed source commission authority is required.');
        app(AccountingCommissionBridge::class)->guard($account);
    }

    private function creditPlan(int $entity, object $en, int $invoiceId, int $amount, object $actor, string $recognitionDate): array
    {
        if (Schema::hasTable('accounting_sales_chargebacks')) {
            foreach (DB::table('accounting_sales_chargebacks')->where('enrollment_id',$en->id)->where('status','confirmed')->lockForUpdate()->get() as $reversal) {
                abort_unless($this->postedJournal($reversal->journal_id),422,'Resolve the pending chargeback before crediting the invoice.');
            }
        }
        $invoice = $this->row('invoices', $entity, $invoiceId, $actor);
        abort_unless((int) $invoice->enrollment_id === (int) $en->id && $this->postedSource('invoice', $invoice->id), 422, 'Credit a posted invoice in this enrollment.');
        $prior = $this->records('credit_notes', $en->id);
        foreach ($prior as $credit) { abort_unless($this->postedJournal($credit->journal_id), 422, 'Post the previous issued credit before preparing another adjustment.'); }
        $allocations = DB::table('accounting_sales_allocations')->where('invoice_id', $invoiceId)->where('status', 'approved')->orderByDesc('id')->lockForUpdate()->get();
        foreach ($allocations as $a) { abort_unless($this->postedSource('allocation', $a->id), 422, 'Resolve pending allocation postings before issuing a credit.'); }
        $credited = (int) $prior->sum('gross_minor');
        abort_unless($amount > 0 && $credited + $amount <= $invoice->gross_minor + app(AccountingDebitNotes::class)->additions($en->id)['gross'], 422, 'Credit exceeds the original invoice consideration.');
        $extra=app(AccountingDebitNotes::class)->additions($en->id);$effectiveGross=(int)$invoice->gross_minor+$extra['gross'];$effectiveNet=(int)$invoice->net_minor+$extra['net'];
        $targetNet = CommissionMath::proportion($effectiveNet, $credited + $amount, $effectiveGross);
        $net = $targetNet - (int) $prior->sum('net_minor'); $vat = $amount - $net;app(AccountingRecognition::class)->salesCredit($entity,$en->id,$effectiveNet-(int)$prior->sum('net_minor')-$net,$recognitionDate);
        $ar = min($amount, max(0, $effectiveGross - (int) $allocations->sum('gross_minor') + app(AccountingChargebacks::class)->released('invoice_id',$invoiceId) - (int) $prior->sum('to_ar_minor')));
        $advance = $amount - $ar; $left = $advance; $releases = [];
        foreach ($allocations as $a) {
            $used = (int) DB::table('accounting_credit_releases as r')->join('accounting_sales_credit_notes as c', 'c.id', '=', 'r.credit_note_id')->where('r.allocation_id', $a->id)->where('c.status', 'issued')->lockForUpdate()->get(['r.gross_minor'])->sum('gross_minor');
            $release = min($left, max(0, (int) $a->gross_minor - $used - app(AccountingChargebacks::class)->released('allocation_id',$a->id,false)));
            if ($release > 0) { $releases[] = ['allocation_id' => (int) $a->id, 'clearing_id' => (int) $a->clearing_id, 'gross_minor' => $release]; $left -= $release; }
        }
        abort_unless($left === 0, 422, 'Paid credit cannot be traced to original posted allocations.');
        return ['net_minor' => $net, 'vat_minor' => $vat, 'to_ar_minor' => $ar, 'to_advance_minor' => $advance,
            'release_snapshot' => json_encode($releases, JSON_THROW_ON_ERROR)];
    }

    private function authorizationLimits(int $entity, object $en, object $r, object $actor): void
    {
        $receipt = $this->row('clearings', $entity, $r->clearing_id, $actor);
        abort_unless((int) $receipt->enrollment_id === (int) $en->id && $this->postedSource('clearing', $receipt->id) && $r->accounting_date >= $receipt->accounting_date,
            422, 'Refund approval must reference posted funds from this enrollment.');
        $allocated = (int) DB::table('accounting_sales_allocations')->where('clearing_id', $receipt->id)->where('status', 'approved')->lockForUpdate()->get()->sum('gross_minor');
        $available = (int) $receipt->gross_minor - $allocated + $this->releasedAdvance($receipt->id) + app(AccountingChargebacks::class)->released('clearing_id',$receipt->id) - $this->reservedRefunds($receipt->id);
        abort_unless($r->gross_minor > 0 && $r->gross_minor <= $available, 422, 'Only unallocated funds or paid credits released from original allocations can be approved for refund.');
        $account = DB::table('accounting_accounts')->where('entity_id', $entity)->where('id', $r->refund_account_id)->lockForUpdate()->first();
        abort_unless($account && $account->posting && $account->type === 'liability' && $account->normal_balance === 'credit' && $account->control_ledger === 'customer'
            && (int) $account->id !== (int) $en->liability_account_id, 422, 'Choose a distinct customer refund-payable control.');
    }

    private function executionLimits(int $entity, object $en, object $r, object $actor): void
    {
        $a = $this->adjustmentRow('refund_authorizations', $entity, $r->authorization_id, $actor);
        abort_unless((int) $a->enrollment_id === (int) $en->id && $a->status === 'approved' && $this->postedJournal($a->journal_id), 422, 'Post the approved refund liability before confirming execution.');
        $used = (int) $this->records('refunds', $en->id)->where('authorization_id', $a->id)->sum('gross_minor');
        abort_unless($r->gross_minor > 0 && $r->gross_minor + $used <= $a->gross_minor, 422, 'Execution exceeds the approved refund liability.');
        abort_unless($r->executed_on <= now('Africa/Cairo')->toDateString() && $r->executed_on >= $a->accounting_date
            && $r->accounting_date >= $r->executed_on, 422, 'Confirm only actual nonfuture execution, not a scheduled or approved request.');
    }

    public function prepareAdjustment(int $entity, string $kind, array $input, object $actor): int
    {
        app(AccountingLedger::class)->entity($entity, $actor, 'prepare');
        app(PermissionPolicy::class)->authorize($kind === 'commission_profiles' ? 'accounting.configure' : 'accounting.sales_prepare', $actor);
        abort_unless($this->adjustmentsEnabled(), 503, 'Financial source adjustments are disabled.');
        $rules = ['command_key' => 'required|uuid', 'enrollment_id' => 'required|integer', 'reason' => 'required|string|min:8|max:2000'];
        if ($kind !== 'commission_profiles') { $rules += ['period_id' => 'required|integer', 'policy_id' => 'required|integer', 'document_date' => 'required|date_format:Y-m-d', 'accounting_date' => 'required|date_format:Y-m-d|after_or_equal:document_date']; }
        $rules += match ($kind) {
            'chargebacks' => ['clearing_id'=>'required|integer','amount'=>'required|string','fee_amount'=>'required|string','fee_account_id'=>'nullable|integer','reversed_on'=>'required|date_format:Y-m-d','reversal_reference'=>'required|string|min:8|max:191','evidence_reference'=>'required|string|min:12|max:4000'],
            'debit_notes'=>['debit_reference'=>'required|string|min:8|max:191','invoice_id'=>'required|integer','tax_version_id'=>'required|integer','amount'=>'required|string','evidence_reference'=>'required|string|min:12|max:2000'],
            'credit_notes' => ['invoice_id' => 'required|integer', 'amount' => 'required|string'],
            'refund_authorizations' => ['clearing_id' => 'required|integer', 'amount' => 'required|string', 'refund_account_id' => 'required|integer'],
            'refunds' => ['authorization_id' => 'required|integer', 'amount' => 'required|string', 'executed_on' => 'required|date_format:Y-m-d', 'execution_reference' => 'required|string|min:8|max:191', 'evidence_reference' => 'required|string|min:12|max:4000'],
            'commission_profiles' => ['cost_account_id' => 'required|integer', 'payable_account_id' => 'required|integer', 'recovery_account_id' => 'required|integer', 'cost_treatment' => 'required|in:expense,deferred_cost'],
            'commission_posts' => ['effect_id' => 'required|integer'],
        };
        abort_if(array_diff(array_keys($input), array_keys($rules)), 422, 'Unsupported adjustment fields.');
        $v = Validator::make($input, $rules)->validate(); $hash = $this->digest(['actor' => $actor->id, 'request' => $v]);
        return DB::transaction(function () use ($entity, $kind, $v, $hash, $actor) {
            $this->lock($entity, $actor, 'prepare'); $en = $this->enrollment($entity, $v['enrollment_id'], $actor);
            if (str_starts_with($kind, 'commission_')) { $this->commissionAccess($en, $actor); }
            if ($kind === 'commission_posts') { $this->commissionAuthority($en); }
            $old = DB::table(self::TABLES[$kind])->where('entity_id', $entity)->where('command_key', $v['command_key'])->lockForUpdate()->first();
            if ($old) { abort_unless(hash_equals($old->request_sha256, $hash), 409, 'Command key already belongs to another adjustment.'); return $old->id; }
            app(AccountingPostInvoicePrices::class)->guardMutation($en->id,$kind);
            $data = $v; if (isset($data['amount'])) { $data['gross_minor'] = AccountingLedger::minor($data['amount']); unset($data['amount']); }
            if ($kind !== 'commission_profiles') { $this->dates($entity, $v); abort_unless($v['accounting_date'] >= $en->starts_on, 422); }
            if ($kind==='debit_notes') { $data+=app(AccountingDebitNotes::class)->plan($entity,$en,(object)$data,$actor); }
            elseif ($kind === 'chargebacks') { $data['fee_minor']=AccountingLedger::minor($data['fee_amount']);unset($data['fee_amount']);$data['fee_account_id']=$data['fee_minor']>0?($data['fee_account_id']??null):null;$data += app(AccountingChargebacks::class)->plan($entity,$en,(object)$data,$actor); }
            elseif ($kind === 'credit_notes') {
                $invoice = $this->row('invoices', $entity, $v['invoice_id'], $actor);
                abort_unless($v['document_date'] >= $invoice->document_date && $v['accounting_date'] >= $invoice->accounting_date, 422, 'Credit dates cannot precede the original invoice.');
                $data += $this->creditPlan($entity, $en, $v['invoice_id'], $data['gross_minor'], $actor,$v['accounting_date']);
            }
            elseif ($kind === 'refund_authorizations') { $this->authorizationLimits($entity, $en, (object) $data, $actor); }
            elseif ($kind === 'refunds') { $this->executionLimits($entity, $en, (object) $data, $actor); }
            elseif ($kind === 'commission_profiles') { app(AccountingCommissionBridge::class)->validateProfile($en, (object) $data); }
            else {
                $effect = DB::table('accounting_commission_effects')->where('entity_id', $entity)->where('enrollment_id', $en->id)->where('id', $v['effect_id'])->lockForUpdate()->first();
                abort_unless($effect && $v['accounting_date'] >= $effect->effective_date, 422, 'Choose an existing commission effect and an eligible accounting date.');
            }
            $id = DB::table(self::TABLES[$kind])->insertGetId(['entity_id' => $entity, ...$data, 'request_sha256' => $hash, 'created_by' => $actor->id, 'created_at' => now()]);
            $this->audit($entity, $actor, 'sales.'.$kind.'.prepared', $id); return $id;
        });
    }

    public function approveAdjustment(int $entity, string $kind, int $id, object $actor): int
    {
        abort_unless($this->adjustmentsEnabled(), 503, 'Financial source adjustments are disabled.');
        return DB::transaction(function () use ($entity, $kind, $id, $actor) {
            $e = $this->lock($entity, $actor, $kind === 'commission_profiles' ? 'policy_approve' : 'sales_approve');
            $enId = DB::table(self::TABLES[$kind])->where('entity_id', $entity)->where('id', $id)->value('enrollment_id');
            abort_unless($enId, 404); $en = $this->enrollment($entity, $enId, $actor);app(AccountingPostInvoicePrices::class)->guardMutation($en->id,$kind,$id);
            if (str_starts_with($kind, 'commission_')) { $this->commissionAccess($en, $actor); }
            if ($kind === 'commission_posts') { $this->commissionAuthority($en); }
            $r = $this->adjustmentRow($kind, $entity, $id, $actor);
            abort_unless((int) $r->created_by !== (int) $actor->id, 422, 'Independent adjustment review is required.');
            if ($r->status === self::FINAL[$kind]) { return $kind === 'commission_profiles' ? $r->id : $r->journal_id; }
            abort_unless($r->status === 'draft', 409); $extra = [];
            if ($kind !== 'commission_profiles') { $this->dates($entity, $r); abort_unless($r->document_date <= now('Africa/Cairo')->toDateString(), 422, 'A future request is not an issued or executed financial event.'); }
            if ($kind==='debit_notes') { abort_unless((int)$e->finance_owner_id===(int)$actor->id,403,'The independent finance owner issues supplementary consideration.');$plan=app(AccountingDebitNotes::class)->plan($entity,$en,$r,$actor);foreach($plan as $key=>$value)abort_unless((int)$r->$key===$value,409); }
            elseif ($kind === 'chargebacks') { $plan=app(AccountingChargebacks::class)->plan($entity,$en,$r,$actor);abort_unless($plan['to_ar_minor']===$r->to_ar_minor && $plan['to_advance_minor']===$r->to_advance_minor && $this->digest(json_decode($plan['release_snapshot'],true))===$this->digest(json_decode($r->release_snapshot,true)),409,'Original reversal capacity changed.'); }
            elseif ($kind === 'credit_notes') {
                $plan = $this->creditPlan($entity, $en, $r->invoice_id, $r->gross_minor, $actor,$r->accounting_date);
                foreach (['net_minor', 'vat_minor', 'to_ar_minor', 'to_advance_minor'] as $key) { abort_unless((int) $r->$key === $plan[$key], 409, 'Credit capacity changed; prepare a new snapshot.'); }
                abort_unless($this->digest(json_decode($r->release_snapshot, true)) === $this->digest(json_decode($plan['release_snapshot'], true)), 409, 'Original payment release plan changed.');
            } elseif ($kind === 'refund_authorizations') { $this->authorizationLimits($entity, $en, $r, $actor); }
            elseif ($kind === 'refunds') { $this->executionLimits($entity, $en, $r, $actor); }
            elseif ($kind === 'commission_profiles') {
                abort_unless((int) $e->finance_owner_id === (int) $actor->id, 403, 'Finance owner approval is required.');
                abort_if((int) DB::table('deals')->where('id', $en->deal_id)->value('salesperson_id') === (int) $actor->id, 403, 'Do not approve your own compensation mapping.');
                $extra = app(AccountingCommissionBridge::class)->activate($en, $r, $actor);
            } else {
                abort_if(DB::table('accounting_commission_posts')->where('effect_id', $r->effect_id)->where('status', 'approved')->lockForUpdate()->first(), 409, 'This commission entry already has a GL booking.');
            }
            if ($kind !== 'commission_profiles') {
                $payload = $this->adjustmentPlan($entity, self::EVENT[$kind], $r, $en);
                $event = DB::table('accounting_sales_events')->insertGetId(['entity_id' => $entity, 'enrollment_id' => $en->id, 'kind' => self::EVENT[$kind], 'source_id' => $id,
                    'journal_payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'payload_sha256' => $this->digest($payload), 'created_by' => $r->created_by, 'created_at' => now()]);
                $extra['journal_id'] = app(AccountingLedger::class)->draft($entity, $payload, User::findOrFail($r->created_by), $event);
            }
            DB::table(self::TABLES[$kind])->where('id', $id)->update(['status' => self::FINAL[$kind], 'approved_by' => $actor->id, 'approved_at' => now(), ...$extra]);
            if ($kind === 'chargebacks') { foreach(json_decode($r->release_snapshot,true)as$release){DB::table('accounting_chargeback_releases')->insert(['entity_id'=>$entity,'chargeback_id'=>$id,...$release]);} }
            if ($kind === 'credit_notes') {
                foreach (json_decode($r->release_snapshot, true) as $release) { DB::table('accounting_credit_releases')->insert(['entity_id' => $entity, 'credit_note_id' => $id, ...$release]); }
            }
            $this->audit($entity, $actor, 'sales.'.$kind.'.'.self::FINAL[$kind], $id, ['cash_execution' => $kind === 'refunds']);
            return $extra['journal_id'] ?? $id;
        });
    }

    private function adjustmentPlan(int $entity, string $kind, object $r, object $en): array
    {
        $lines = []; $add = function ($account, $debit, $credit) use (&$lines) { if ($debit || $credit) { $lines[] = ['account_id' => (int) $account, 'debit' => CommissionMath::money((int) $debit), 'credit' => CommissionMath::money((int) $credit)]; } };
        if ($kind==='debit_note') { $add($en->receivable_account_id,$r->gross_minor,0);$add($en->liability_account_id,0,$r->net_minor);$add($en->tax_account_id,0,$r->vat_minor); }
        elseif ($kind === 'chargeback') { $add($en->receivable_account_id,$r->to_ar_minor,0);$add($en->liability_account_id,$r->to_advance_minor,0);$add($r->fee_account_id,$r->fee_minor,0);$add($en->bank_account_id,0,$r->gross_minor+$r->fee_minor); }
        elseif ($kind === 'credit_note') {
            $add($en->liability_account_id, $r->net_minor, 0); $add($en->tax_account_id, $r->vat_minor, 0);
            $add($en->receivable_account_id, 0, $r->to_ar_minor); $add($en->liability_account_id, 0, $r->to_advance_minor);
        } elseif ($kind === 'refund_authorization') { $add($en->liability_account_id, $r->gross_minor, 0); $add($r->refund_account_id, 0, $r->gross_minor); }
        elseif ($kind === 'refund') {
            $a = DB::table('accounting_refund_authorizations')->find($r->authorization_id); $add($a->refund_account_id, $r->gross_minor, 0); $add($en->bank_account_id, 0, $r->gross_minor);
        } else {
            $effect = DB::table('accounting_commission_effects')->where('entity_id', $entity)->where('enrollment_id', $en->id)->find($r->effect_id);
            abort_unless($effect, 422); $lines = json_decode($effect->lines, true, flags: JSON_THROW_ON_ERROR);
        }
        return ['command_key' => $r->command_key, 'period_id' => (int) $r->period_id, 'policy_id' => (int) $r->policy_id, 'document_date' => $r->document_date,
            'accounting_date' => $r->accounting_date, 'exhibition_id' => (int) $en->exhibition_id, 'source_reference' => 'Sales '.$kind.' #'.$r->id,
            'description' => 'Approved sales '.$kind.': '.$r->reason, 'lines' => $lines];
    }

    public function beforeAdjustmentPost(object $journal, object $event, object $actor): void
    {
        abort_unless($this->adjustmentsEnabled(), 503, 'Adjustment posting dependency is disabled.');
        if($event->kind==='debit_note')abort_unless(app(AccountingDebitNotes::class)->available(),503);
        if ($event->kind==='chargeback') { abort_unless(app(AccountingChargebacks::class)->available(),503,'Chargeback posting is disabled.'); }
        $kind = array_search($event->kind, self::EVENT, true); $en = $this->enrollment($journal->entity_id, $event->enrollment_id, $actor);
        if ($kind === 'commission_posts') { $this->commissionAccess($en, $actor); $this->commissionAuthority($en); }
        $r = $this->adjustmentRow($kind, $journal->entity_id, $event->source_id, $actor);
        abort_unless($r->status === self::FINAL[$kind] && (int) $r->journal_id === (int) $journal->id, 422);
        if($kind==='debit_notes')app(AccountingDebitNotes::class)->plan($journal->entity_id,$en,$r,$actor);
        $plan = $this->adjustmentPlan($journal->entity_id, $event->kind, $r, $en);
        abort_unless(hash_equals($event->payload_sha256, $this->digest($plan)), 409, 'Adjustment evidence changed.');
        foreach (['period_id', 'policy_id', 'document_date', 'accounting_date', 'exhibition_id', 'source_reference', 'description'] as $field) { abort_unless((string) $journal->$field === (string) $plan[$field], 409); }
        $lines = DB::table('accounting_journal_lines')->where('journal_id', $journal->id)->orderBy('line_number')->lockForUpdate()->get();
        abort_unless($lines->count() === count($plan['lines']), 409);
        $employee = null;
        if ($kind === 'commission_posts') {
            $effect = DB::table('accounting_commission_effects')->find($r->effect_id);
            $employee = DB::table('commission_ledger_entries')->where('id', $effect->commission_entry_id)->value('salesperson_id');
        }
        foreach ($lines as $index => $line) {
            $want = $plan['lines'][$index]; abort_unless((int) $line->account_id === $want['account_id'] && (int) $line->debit_minor === AccountingLedger::minor($want['debit']) && (int) $line->credit_minor === AccountingLedger::minor($want['credit']), 409);
            $control = DB::table('accounting_accounts')->where('id', $line->account_id)->value('control_ledger');
            $values = ['entity_id' => $journal->entity_id, 'event_id' => $event->id, 'journal_id' => $journal->id, 'journal_line_id' => $line->id,
                'account_id' => $line->account_id, 'debit_minor' => $line->debit_minor, 'credit_minor' => $line->credit_minor, 'created_at' => now()];
            if ($control === 'customer') { DB::table('accounting_customer_entries')->insert([...$values, 'client_id' => $en->client_id, 'exhibition_id' => $en->exhibition_id]); }
            elseif ($control === 'employee') { abort_unless($employee && $kind === 'commission_posts', 422); DB::table('accounting_employee_entries')->insert([...$values, 'employee_id' => $employee]); }
        }
    }

    public function afterSourcePost(object $journal, object $actor): void
    {
        $event = DB::table('accounting_sales_events')->where('journal_id', $journal->id)->first();
        if ($event && in_array($event->kind, ['clearing', 'credit_note', 'refund', 'chargeback'], true)) { app(AccountingCommissionBridge::class)->sourcePosted($event, $actor); }app(AccountingPostInvoicePrices::class)->afterPost($journal);
    }

    public function adjustmentOverview(int $entity, $enrollments, object $actor): array
    {
        if (!Schema::hasTable('accounting_sales_credit_notes')) { return ['adjustments_enabled' => false]; }
        $result = ['adjustments_enabled' => $this->adjustmentsEnabled(), 'debit_notes_enabled'=>app(AccountingDebitNotes::class)->available(), 'chargebacks_enabled'=>app(AccountingChargebacks::class)->available()];
        $original=Schema::hasTable('accounting_customer_opening_adjustments')?DB::table('accounting_customer_opening_adjustments')->where('entity_id',$entity)->whereIn('enrollment_id',$enrollments->pluck('id'))->get():collect();
        $commissionDeals = app(PermissionPolicy::class)->allows('commissions.view', $actor)
            ? app(CommissionAccess::class)->commissions($actor)->pluck('deal_id') : collect();
        $commissionEnrollments = $enrollments->whereIn('deal_id', $commissionDeals)->pluck('id');
        foreach (self::TABLES as $kind => $table) {
            if(!Schema::hasTable($table)){ $result[$kind]=collect();continue; }
            $rows = $this->scoped(DB::table($table)->where('entity_id', $entity)->whereIn('enrollment_id', $enrollments->pluck('id')), $actor)->orderByDesc('id')->get();
            if (str_starts_with($kind, 'commission_')) { $rows = $rows->whereIn('enrollment_id', $commissionEnrollments)->values(); }
            foreach ($rows as $r) { if (property_exists($r, 'journal_id')) { $r->journal_status = $r->journal_id ? DB::table('accounting_journals')->where('id', $r->journal_id)->value('status') : null; } }
            foreach($rows as$r){$native=$original->first(fn($a)=>$a->kind===($kind==='credit_notes'?'credit_note':($kind==='chargebacks'?'chargeback':''))&&(int)$a->source_id===(int)$r->id);if($native){$r->historical_opening=true;$r->original_kind=$native->native_kind;$r->original_workflow_id=$native->workflow_request_id;}}
            $result[$kind] = $rows;
        }
        $result['commission_effects'] = DB::table('accounting_commission_effects as e')->join('commission_ledger_entries as c', 'c.id', '=', 'e.commission_entry_id')
            ->join('users as u', 'u.id', '=', 'c.salesperson_id')->where('e.entity_id', $entity)->whereIn('e.enrollment_id', $commissionEnrollments)
            ->orderByDesc('e.id')->get(['e.*', 'c.salesperson_id as employee_id', 'u.name as employee_name', 'c.kind as commission_kind']);
        return $result;
    }
}
