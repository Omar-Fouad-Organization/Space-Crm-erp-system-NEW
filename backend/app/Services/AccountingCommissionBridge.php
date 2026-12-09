<?php

namespace App\Services;

use Illuminate\Support\Facades\{DB, Schema};

/** Opt-in source recognition and GL mirror of the existing commission ledger. */
class AccountingCommissionBridge
{
    private function costPolicy(int $entity, string $date, string $treatment): void
    {
        $policy = app(AccountingGovernance::class)->effective('policy', $entity, $date);
        $rules = $policy ? json_decode($policy->rules, true, flags: JSON_THROW_ON_ERROR) : [];
        abort_unless(($rules['commission_cost'] ?? null) === $treatment, 422, 'The approved effective policy must explicitly agree with the commission cost treatment.');
    }

    public function validateProfile(object $en, object $p): void
    {
        abort_if(app(AccountingCustomerOpening::class)->adoption($en->id),422,'Historical commission lots require a separately reconciled continuity path.');
        abort_unless(app(CommissionLedger::class)->enabled(), 503, 'The existing commission ledger must be enabled.');
        $this->costPolicy($en->entity_id, $en->starts_on, $p->cost_treatment);
        abort_if(DB::table('accounting_sales_clearings')->where('enrollment_id', $en->id)->where('status', 'confirmed')->lockForUpdate()->first(), 422, 'Commission enrollment must precede the first confirmed clearing.');
        abort_if(DB::table('accounting_sales_commission_profiles')->where('enrollment_id', $en->id)->where('status', 'approved')->lockForUpdate()->first(), 409, 'A reviewed commission mapping already exists.');
        $deal = DB::table('deals')->where('id', $en->deal_id)->lockForUpdate()->firstOrFail();
        abort_unless($deal->type === 'booth' && CommissionMath::terms($deal)['rate'] == 5, 422, 'This stream supports the existing fixed five percent booth policy only.');
        $commission = DB::table('commissions')->where('deal_id', $en->deal_id)->lockForUpdate()->first();
        abort_unless($commission && $commission->status === 'pending' && $commission->salesperson_id === $deal->salesperson_id, 422, 'An existing unpaid attributed commission record is required.');
        $ledger = app(CommissionLedger::class); $a = $ledger->account($en->deal_id, true);
        if ($a) {
            $b = $ledger->balances($a->id);
            abort_unless($a->status === 'inactive' && collect($b)->except('potential_delta')->every(fn ($v) => $v === 0), 422, 'Historical entitlements require a separately reviewed cutover.');
            abort_unless((int) $ledger->version($a)->salesperson_id === (int) $commission->salesperson_id, 422, 'Preserve the original approved attribution.');
            abort_if(DB::table('commission_ledger_entries')->where('account_id', $a->id)->whereNotIn('kind', ['terms', 'cancellation', 'credit_ceiling'])->lockForUpdate()->first(), 422, 'Previously recognized lots require a historical cutover even when their net balance is zero.');
            abort_if(DB::table('commission_actions')->where('account_id', $a->id)->where('status', 'pending')->lockForUpdate()->first(), 422, 'Resolve pending commission actions first.');
        }
        foreach (['cost', 'payable', 'recovery'] as $key) {
            $a = DB::table('accounting_accounts')->where('entity_id', $en->entity_id)->where('id', $p->{$key.'_account_id'})->lockForUpdate()->first();
            $type = $key === 'payable' ? 'liability' : ($key === 'recovery' || $p->cost_treatment === 'deferred_cost' ? 'asset' : 'expense');
            abort_unless($a && $a->posting && $a->type === $type && $a->normal_balance === ($key === 'payable' ? 'credit' : 'debit')
                && $a->control_ledger === ($key === 'cost' ? null : 'employee'), 422, 'Commission accounts must match the reviewed cost treatment and employee controls.');
        }
    }

    public function activate(object $en, object $p, object $actor): array
    {
        $this->validateProfile($en, $p); $l = app(CommissionLedger::class);
        $a = $l->account($en->deal_id, true);
        if (!$a) {
            $c = DB::table('commissions')->where('deal_id', $en->deal_id)->firstOrFail();
            $id = DB::table('commission_accounts')->insertGetId(['deal_id' => $en->deal_id, 'commission_id' => $c->id,
                'original_salesperson_id' => $c->salesperson_id, 'currency' => 'EGP', 'recognition_mode' => 'new_cash', 'status' => 'inactive', 'created_by' => $actor->id, 'created_at' => now()]);
            $a = DB::table('commission_accounts')->find($id);
        }
        // Pending CRM receipts are not confirmed cash. Switch the read authority
        // transactionally before deriving the first prospective source version.
        DB::table('commission_accounts')->where('id', $a->id)->update(['recognition_mode' => 'cleared_sales']);
        $v = $l->createVersion($a, DB::table('deals')->find($en->deal_id), $actor->id, 'Owner-reviewed cleared-sales commission enrollment: '.$p->reason);
        DB::table('commission_accounts')->where('id', $a->id)->update(['recognition_mode' => 'cleared_sales', 'status' => 'active']);
        return ['commission_account_id' => $a->id, 'commission_version_id' => $v->id];
    }

    public function guard(object $a, ?string $kind = null): void
    {
        app(AccountingHistoricalCommissions::class)->guard($a,$kind);
        if ($a->recognition_mode !== 'cleared_sales') { return; }
        abort_unless($a->status === 'active', 503, 'The reviewed cleared-sales commission authority is inactive.');
        abort_unless(app(AccountingSalesAdjustments::class)->adjustmentsEnabled() && app(CommissionLedger::class)->enabled(), 503, 'Cleared-sales commission dependencies are unavailable.');
        abort_if(in_array($kind, ['offset', 'attribution', 'activate', 'historical_baseline', 'version'], true), 422, 'This fixed source policy requires a separately reviewed prospective amendment.');
    }

    public function sourcePosted(object $event, object $actor): void
    {
        app(AccountingJointOpening::class)->sourcePosted($event,$actor);
        if (!Schema::hasTable('accounting_sales_commission_profiles')) { return; }
        $p = DB::table('accounting_sales_commission_profiles')->where('enrollment_id', $event->enrollment_id)->where('status', 'approved')->lockForUpdate()->first();
        if (!$p) { return; }
        $a = DB::table('commission_accounts')->where('id', $p->commission_account_id)->lockForUpdate()->firstOrFail(); $this->guard($a);
        $l = app(CommissionLedger::class); $v = $l->version($a);
        abort_unless((int) $v->id === app(AccountingProspectivePolicies::class)->authority($a,(int)$p->commission_version_id), 409, 'Source commission policy changed.');
        if(app(AccountingProspectivePolicies::class)->latest($a->id)&&$event->kind==='clearing')$this->costPolicy($event->entity_id,DB::table('accounting_sales_clearings')->find($event->source_id)->accounting_date,$p->cost_treatment);if(app(AccountingProspectivePolicies::class)->sourcePosted($a,$event,$actor,'sales'))return;
        $key = 'sales:'.$event->kind.':'.$event->source_id;
        if (DB::table('commission_ledger_entries')->where('event_key', $key)->lockForUpdate()->first()) { return; }
        $b = $l->balances($a->id);
        if ($event->kind === 'clearing') {
            $r = DB::table('accounting_sales_clearings')->find($event->source_id);
            $this->costPolicy($event->entity_id, $r->accounting_date, $p->cost_treatment);
            $cash = $this->cash($a->id); $gross = CommissionMath::cents($v->gross_contract); $ceiling = CommissionMath::cents($v->approved_ceiling);
            $earned = min(max(0, $b['potential_delta'] - $b['earned_delta']), max(0,
                CommissionMath::proportion($ceiling, $cash['net'] + $r->gross_minor, $gross) - CommissionMath::proportion($ceiling, $cash['net'], $gross)));
            $l->append($a, $v, 'accrual', $key, $actor->id, 'Earned only on independently reviewed posted settlement.',
                ['payment_id' => $r->payment_id, 'receipt_cash_basis' => $r->gross_minor, 'earned_delta' => $earned, 'sales_cash_delta' => $r->gross_minor, 'effective_date' => $r->cleared_on]);
        } elseif ($event->kind === 'credit_note') {
            $r = DB::table('accounting_sales_credit_notes')->find($event->source_id); $cash = $this->cash($a->id);
            $target = CommissionMath::proportion(CommissionMath::cents($v->approved_ceiling), max(0, CommissionMath::cents($v->gross_contract) - $cash['credits'] - $r->gross_minor), CommissionMath::cents($v->gross_contract));
            $l->append($a, $v, 'credit_ceiling', $key, $actor->id, 'Credit reduces unearned potential; no returned cash is assumed.',
                ['potential_delta' => min(0, max($target, $b['earned_delta']) - $b['potential_delta']), 'sales_credit_delta' => $r->gross_minor, 'effective_date' => $r->document_date]);
        } elseif (in_array($event->kind,['refund','chargeback'],true)) {
            $r = DB::table($event->kind==='refund'?'accounting_sales_refunds':'accounting_sales_chargebacks')->find($event->source_id);
            $clearingId=$event->kind==='refund'?DB::table('accounting_refund_authorizations')->where('id',$r->authorization_id)->value('clearing_id'):$r->clearing_id;$clearing=DB::table('accounting_sales_clearings')->find($clearingId);
            $lot = DB::table('commission_ledger_entries')->where('event_key', 'sales:clearing:'.$clearing->id)->lockForUpdate()->firstOrFail();
            $state = $l->lots($a->id)[$lot->id];
            $previous = DB::table('commission_ledger_entries')->where('source_entry_id', $lot->id)->lockForUpdate()->get()->sum(fn ($e) => -CommissionMath::cents($e->sales_cash_delta));
            $target = CommissionMath::proportion(CommissionMath::cents($lot->earned_delta), $previous + $r->gross_minor, CommissionMath::cents($lot->receipt_cash_basis));
            $reversal = $target - (CommissionMath::cents($lot->earned_delta) - $state['earned_delta']);
            abort_unless($reversal >= 0 && $reversal <= $state['earned_delta'], 409, 'Refund exceeds original commission lot.');
            $cash = $this->cash($a->id);
            $ceiling = CommissionMath::proportion(CommissionMath::cents($v->approved_ceiling), max(0, CommissionMath::cents($v->gross_contract) - $cash['credits']), CommissionMath::cents($v->gross_contract));
            $l->append($a, $v, 'reversal', $key, $actor->id, 'Executed refund reverses original settlement lot and rate exactly once.',
                ['source_entry_id' => $lot->id, 'payment_id' => $lot->payment_id, 'earned_delta' => -$reversal,
                    'potential_delta' => min(0, max($ceiling, $b['earned_delta'] - $reversal) - $b['potential_delta']),
                    'approved_delta' => -max(0, $state['approved_delta'] - ($state['earned_delta'] - $reversal)), 'sales_cash_delta' => -$r->gross_minor, 'effective_date' => $event->kind==='refund'?$r->executed_on:$r->reversed_on]);
        }
    }

    public function cash(int $account): array
    {
        $rows = DB::table('commission_ledger_entries')->where('account_id', $account)->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get();
        $gross = 0; $refunds = 0; $credits = 0;
        foreach ($rows as $r) { $d = CommissionMath::cents($r->sales_cash_delta); $gross += max(0, $d); $refunds += max(0, -$d); $credits += CommissionMath::cents($r->sales_credit_delta); }
        return ['gross' => $gross, 'refunds' => $refunds, 'net' => $gross - $refunds, 'credits' => $credits];
    }

    public function captureEntry(object $a, int $id): void
    {
        app(AccountingHistoricalCommissions::class)->capture($a,$id);
        if ($a->recognition_mode !== 'cleared_sales') { return; } $this->guard($a);
        $p = DB::table('accounting_sales_commission_profiles')->where('commission_account_id', $a->id)->where('status', 'approved')->lockForUpdate()->first();
        abort_unless($p, 503, 'A reviewed source commission mapping is required.');
        $e = DB::table('commission_ledger_entries')->find($id); $en = DB::table('accounting_sales_enrollments')->find($p->enrollment_id);
        $lines = []; $add = function ($account, $debit, $credit) use (&$lines) { if ($debit || $credit) { $lines[] = ['account_id' => (int) $account, 'debit' => CommissionMath::money($debit), 'credit' => CommissionMath::money($credit)]; } };
        $earned = CommissionMath::cents($e->earned_delta); $paid = CommissionMath::cents($e->cash_paid_delta); $recovered = CommissionMath::cents($e->cash_recovered_delta);
        if ($earned > 0) { $add($p->cost_account_id, $earned, 0); $add($p->payable_account_id, 0, $earned); }
        elseif ($earned < 0) {
            $state = app(CommissionLedger::class)->lots($a->id)[$e->source_entry_id];
            $settled = $state['cash_paid_delta'] - $state['cash_recovered_delta'];
            $before = max(0, $settled - ($state['earned_delta'] - $earned));
            $recovery = $state['clawback'] - $before;
            abort_unless($recovery >= 0 && $recovery <= -$earned, 409);
            $add($p->payable_account_id, -$earned - $recovery, 0); $add($p->recovery_account_id, $recovery, 0); $add($p->cost_account_id, 0, -$earned);
        } elseif ($paid > 0) { $add($p->payable_account_id, $paid, 0); $add($en->bank_account_id, 0, $paid); }
        elseif ($recovered > 0) { $add($en->bank_account_id, $recovered, 0); $add($p->recovery_account_id, 0, $recovered); }
        if (!$lines) { return; }
        DB::table('accounting_commission_effects')->insert(['entity_id' => $en->entity_id, 'enrollment_id' => $en->id, 'commission_entry_id' => $id,
            'lines' => json_encode($lines, JSON_THROW_ON_ERROR), 'effective_date' => $e->effective_date, 'created_at' => now()]);
    }
}
