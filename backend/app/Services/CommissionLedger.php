<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Synchronous posting under the receipt/adjustment transaction and deal lock. */
class CommissionLedger
{
    public const DELTAS = ['potential_delta', 'earned_delta', 'approved_delta', 'cash_paid_delta',
        'offset_paid_delta', 'cash_recovered_delta', 'offset_recovered_delta'];

    public function enabled(): bool
    {
        return (bool) config('commission_ledger.enabled') && Schema::hasTable('commission_accounts');
    }

    public function guardFinancialWrite(int $deal): void
    {
        if(Schema::hasTable('commission_accounts')){$account=DB::table('commission_accounts')->where('deal_id',$deal)->lockForUpdate()->first();if($account)app(AccountingHistoricalCommissions::class)->guard($account);}
        // Turning off a posting dependency must not revert an enrolled deal to the
        // legacy writer and silently omit its next receipt/refund/commission event.
        if (!config('commission_ledger.enabled') && Schema::hasTable('commission_accounts')) {
            abort_if(DB::table('commission_accounts')->where('deal_id', $deal)->where('status', 'active')->lockForUpdate()->first(),
                503, 'Financial writes are frozen: this deal has an active cash commission policy but its ledger is disabled.');
        }
    }

    public function account(int $deal, bool $lock = false): ?object
    {
        if (!$this->enabled()) {
            return null;
        }
        return DB::table('commission_accounts')->where('deal_id', $deal)->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    public function version(object $account): object
    {
        return DB::table('commission_policy_versions')->where('account_id', $account->id)
            ->where('version', $account->current_version)->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->firstOrFail();
    }

    public function balances(int $account, ?int $employee = null): array
    {
        $query = DB::table('commission_ledger_entries')->where('account_id', $account);
        if ($employee !== null) {
            $query->where('salesperson_id', $employee);
        }
        // Current locking reads avoid an earlier REPEATABLE READ snapshot after waiting
        // for another receipt's deal lock. Decimal sums never pass through floats.
        $rows = $query->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get(self::DELTAS);
        $totals = array_fill_keys(self::DELTAS, 0);
        foreach ($rows as $row) foreach (self::DELTAS as $field) $totals[$field] += CommissionMath::cents((string) $row->$field);
        return $totals;
    }

    public function cash(int $deal): array
    {
        $a = $this->account($deal);
        if($a&&($joint=app(AccountingJointOpening::class)->link($a->id)))return app(AccountingJointOpening::class)->cash($joint);
        if ($a && $a->recognition_mode === 'cleared_sales') { return app(AccountingCommissionBridge::class)->cash($a->id); }
        $ids = DB::table('payment_schedules')->where('deal_id', $deal)->pluck('id');
        $sum = fn ($q) => $q->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get(['amount'])
            ->reduce(fn ($sum, $row) => $sum + CommissionMath::cents((string) $row->amount), 0);
        $gross = $sum(DB::table('payments')->whereIn('payment_schedule_id', $ids));
        $refunds = $sum(DB::table('workflow_requests')->where('deal_id', $deal)
            ->where('status', 'approved')->whereIn('kind', ['refund', 'receipt_reversal']));
        $credits = $sum(DB::table('workflow_requests')->where('deal_id', $deal)
            ->where('status', 'approved')->where('kind', 'credit_note'));
        return ['gross' => $gross, 'refunds' => $refunds, 'net' => $gross - $refunds, 'credits' => $credits];
    }

    public function scheduleCash(int $schedule): array
    {
        $payments = DB::table('payments')->where('payment_schedule_id', $schedule)->lockForUpdate()->get();
        $gross = $payments->reduce(fn ($sum, $row) => $sum + CommissionMath::cents($row->amount), 0);
        $refunds = DB::table('workflow_requests')->whereIn('payment_id', $payments->pluck('id'))->where('status', 'approved')
            ->whereIn('kind', ['refund', 'receipt_reversal'])->lockForUpdate()->get()
            ->reduce(fn ($sum, $row) => $sum + CommissionMath::cents($row->amount), 0);
        $credits = DB::table('workflow_requests')->where('payment_schedule_id', $schedule)->where('status', 'approved')
            ->where('kind', 'credit_note')->lockForUpdate()->get()
            ->reduce(fn ($sum, $row) => $sum + CommissionMath::cents($row->amount), 0);
        return ['net' => $gross - $refunds, 'credits' => $credits];
    }

    public function lots(int $account, ?int $employee = null): array
    {
        $rows = DB::table('commission_ledger_entries')->where('account_id', $account)
            ->whereIn('kind', ['accrual', 'opening'])->when($employee !== null, fn ($q) => $q->where('salesperson_id', $employee))
            ->orderBy('id')->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get();
        $lots = [];
        $corrections = DB::table('commission_ledger_entries')->where('account_id', $account)->whereIn('source_entry_id', $rows->pluck('id'))
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get()->groupBy('source_entry_id');
        foreach ($rows as $row) {
            $totals = [];
            foreach (self::DELTAS as $field) {
                $totals[$field] = CommissionMath::cents((string) $row->$field);
                foreach ($corrections[$row->id] ?? [] as $correction) $totals[$field] += CommissionMath::cents((string) $correction->$field);
            }
            $settled = $totals['cash_paid_delta'] + $totals['offset_paid_delta']
                - $totals['cash_recovered_delta'] - $totals['offset_recovered_delta'];
            $lots[$row->id] = ['entry' => $row, ...$totals,
                'awaiting' => max(0, $totals['earned_delta'] - $totals['approved_delta']),
                'payable' => max(0, $totals['approved_delta'] - $settled),
                'outstanding' => max(0, $totals['earned_delta'] - $settled),
                'clawback' => max(0, $settled - $totals['earned_delta'])];
        }
        return $lots;
    }

    public function append(object $account, object $version, string $kind, string $key, int $actor, string $reason, array $values = []): int
    {
        abort_unless(DB::transactionLevel() > 0, 500, 'Commission posting requires an owning transaction.');
        $existing = DB::table('commission_ledger_entries')->where('event_key', $key)->lockForUpdate()->first();
        if ($existing) {
            abort_unless($existing->account_id === $account->id && $existing->kind === $kind, 409, 'Commission event identity conflict.');
            return $existing->id;
        }
        $data = ['account_id' => $account->id, 'deal_id' => $account->deal_id, 'version_id' => $version->id,
            'salesperson_id' => $version->salesperson_id, 'currency' => $account->currency,
            'kind' => $kind, 'event_key' => $key, 'actor_id' => $actor, 'reason' => $reason,
            'created_at' => now(), 'effective_date' => (app(AccountingHistoricalCommissions::class)->profile($account->id) ? now('Africa/Cairo') : now())->toDateString()];
        foreach ($values as $field => $value) {
            $data[$field] = in_array($field, self::DELTAS, true) || in_array($field, ['receipt_cash_basis', 'precutover_refunds', 'sales_cash_delta', 'sales_credit_delta'], true)
                ? CommissionMath::money($value) : $value;
        }
        $id = DB::table('commission_ledger_entries')->insertGetId($data);
        app(AccountingCommissionBridge::class)->captureEntry($account, $id);
        return $id;
    }

    public function createVersion(object $account, object $deal, int $actor, string $reason, ?int $workflow = null, ?int $employee = null, ?array $historical = null, ?int $prospective = null): object
    {
        if($prospective!==null){abort_if($workflow!==null||$employee!==null||$historical!==null,422);$historical=app(AccountingProspectivePolicies::class)->authorizeVersion($account,$deal,$actor,$prospective);}else app(AccountingCommissionBridge::class)->guard($account, 'version');
        $cash = $this->cash($deal->id);
        $balance = $this->balances($account->id);
        $terms = $historical ?? CommissionMath::terms($deal);
        $ceiling = $historical ? $terms['ceiling'] : CommissionMath::proportion($terms['ceiling'], max(0, $terms['gross'] - $cash['credits']), $terms['gross']);
        if (in_array($deal->status, ['cancelled', 'closed_lost'], true) && !$historical) {
            $ceiling = 0;
        }
        $earned = $balance['earned_delta'];
        $remainingCash = $terms['gross'] - $cash['credits'] - $cash['net'];
        if ($ceiling < $earned || $remainingCash < 0 || ($remainingCash === 0 && $ceiling !== $earned && !$historical)) {
            throw ValidationException::withMessages(['commission' => 'A prospective policy revision cannot rewrite earned entitlements or recognize extra commission without a future cash receipt.']);
        }
        $number = (int) DB::table('commission_policy_versions')->where('account_id', $account->id)->max('version') + 1;
        $id = DB::table('commission_policy_versions')->insertGetId([
            'account_id' => $account->id, 'version' => $number,
            'salesperson_id' => $employee ?? ($number > 1 ? $this->version($account)->salesperson_id : $account->original_salesperson_id),
            'rate' => $terms['rate'], 'basis_rule' => $historical ? $terms['basis_rule'] : 'net_after_discount_excluding_vat',
            'commissionable_basis' => CommissionMath::money($terms['net']), 'gross_contract' => CommissionMath::money($terms['gross']),
            'vat' => CommissionMath::money($terms['vat']), 'approved_ceiling' => CommissionMath::money($ceiling),
            'allocation_pool' => CommissionMath::money(max(0, $ceiling - $earned)),
            'allocation_cash_basis' => CommissionMath::money(max(0, $remainingCash)),
            'workflow_request_id' => $workflow, 'created_by' => $actor, 'approved_by' => $actor,
            'reason' => $reason, 'effective_at' => now(), 'created_at' => now(),
        ]);
        if($prospective!==null)app(AccountingProspectivePolicies::class)->recordVersion($prospective,DB::table('commission_policy_versions')->find($id));
        DB::table('commission_accounts')->where('id', $account->id)->update(['current_version' => $number]);
        $version = DB::table('commission_policy_versions')->find($id);
        $this->append($account, $version, 'terms', 'terms:'.$account->id.':'.$number, $actor, $reason,
            ['potential_delta' => $ceiling - $balance['potential_delta'], 'workflow_request_id' => $workflow,...($prospective!==null?['effective_date'=>app(AccountingProspectivePolicies::class)->effectiveDate($prospective)]:[])]);
        return $version;
    }

    public function onDealSaved(?object $before, object $deal, object $commission, int $actor, bool $approved = false, ?int $workflow = null): void
    {
        if (!$this->enabled()) {
            return;
        }
        $account = $this->account($deal->id, true);
        if (!$before) {
            $id = DB::table('commission_accounts')->insertGetId(['deal_id' => $deal->id, 'commission_id' => $commission->id,
                'original_salesperson_id' => $commission->salesperson_id, 'currency' => $deal->currency,
                'recognition_mode' => 'new_cash', 'status' => config('commission_ledger.new_deals_enabled') ? 'active' : 'inactive',
                'created_by' => $actor, 'created_at' => now()]);
            $account = DB::table('commission_accounts')->find($id);
            $this->createVersion($account, $deal, $actor, 'New deal: negotiated net excluding VAT; receipt-linked recognition.');
        } elseif ($account) {
            $changed = false;
            foreach (['amount', 'base_price', 'discount_percentage', 'tax_percentage', 'commission_percentage'] as $field) {
                $changed = $changed || (string) ($before->$field ?? '') !== (string) ($deal->$field ?? '');
            }
            if ($changed) {
                abort_unless($approved && $workflow, 422, 'Use the independently reviewed pricing/rate workflow for a versioned commission policy change.');
                $this->createVersion($account, $deal, $actor, 'Prospective policy revision from approved workflow '.$workflow, $workflow);
            }
            if (in_array($deal->status, ['cancelled', 'closed_lost'], true) && !in_array($before->status, ['cancelled', 'closed_lost'], true)) {
                $balance = $this->balances($account->id);
                $this->append($account, $this->version($account), 'cancellation', 'cancel:'.$account->id, $actor,
                    'Deal cancelled; no non-cash earned commission created.', ['potential_delta' => -max(0, $balance['potential_delta'] - $balance['earned_delta'])]);
            }
        }
    }

    public function receipt(object $payment, int $actor): void
    {
        if (!$this->enabled()) {
            return;
        }
        DB::transaction(function () use ($payment, $actor): void {
        $payment = DB::table('payments')->find($payment->id);
        abort_unless($payment, 404);
        $dealId = DB::table('payment_schedules')->where('id', $payment->payment_schedule_id)->value('deal_id');
        DB::table('deals')->where('id', $dealId)->lockForUpdate()->firstOrFail();
        $account = $this->account((int) $dealId, true);
        if (!$account || app(AccountingJointOpening::class)->link($account->id) || $account->recognition_mode === 'cleared_sales' || $account->status !== 'active' || $payment->id <= $account->cutover_payment_id
            || DB::table('commission_ledger_entries')->where('event_key', 'receipt:'.$payment->id)->lockForUpdate()->first()) {
            return;
        }
        app(AccountingProspectivePolicies::class)->guardDate($account->deal_id,$payment->paid_date);$version = $this->version($account);
        $balance = $this->balances($account->id);
        $cash = $this->cash($account->deal_id);
        $deal = DB::table('deals')->find($account->deal_id);
        abort_unless($deal->status === 'closed_won' && $deal->currency === $account->currency, 422, 'Receipt commission authority changed.');
        $left = max(0, $balance['potential_delta'] - $balance['earned_delta']);
        $amount = CommissionMath::cents((string) $payment->amount);
        $earned = $cash['net'] === CommissionMath::cents((string) $deal->amount) - $cash['credits']
            ? $left : min($left, CommissionMath::proportion(CommissionMath::cents($version->allocation_pool), $amount, max(1, CommissionMath::cents($version->allocation_cash_basis))));
        $this->append($account, $version, 'accrual', 'receipt:'.$payment->id, $actor,
            'Earned from actual eligible customer receipt; final qualifying receipt absorbs rounding.',
            ['payment_id' => $payment->id, 'earned_delta' => $earned, 'receipt_cash_basis' => $amount,
                'effective_date' => $payment->paid_date]);
        }, 3);
    }

    public function adjustment(object $adjustment, int $actor): void
    {
        if (!$this->enabled()) {
            return;
        }
        DB::transaction(function () use ($adjustment, $actor): void {
        $adjustment = DB::table('workflow_requests')->find($adjustment->id);
        abort_unless($adjustment && $adjustment->status === 'approved', 422, 'Only approved authoritative adjustments can affect commission.');
        DB::table('deals')->where('id', $adjustment->deal_id)->lockForUpdate()->firstOrFail();
        $account = $this->account($adjustment->deal_id, true);
        if (!$account || ($account->status !== 'active' && $adjustment->kind !== 'credit_note')) {
            return;
        }
        if ($adjustment->id <= $account->cutover_adjustment_id) {
            // Request order is not approval order: an older pending request may
            // acquire its cash effect only AFTER the reviewed opening snapshot.
            $opening = DB::table('commission_actions')->where('account_id', $account->id)
                ->where('kind', 'historical_baseline')->where('status', 'approved')->first();
            $payload = $opening ? json_decode($opening->payload, true, flags: JSON_THROW_ON_ERROR) : [];
            abort_unless(isset($payload['opening_adjustment_ids']) && is_array($payload['opening_adjustment_ids']),
                409, 'Historical adjustment membership requires an explicitly reviewed opening snapshot.');
            if (in_array((int) $adjustment->id, array_map('intval', $payload['opening_adjustment_ids']), true)) {
                return;
            }
        }
        if (in_array($adjustment->kind, ['refund', 'receipt_reversal'], true)) {
            $lot = DB::table('commission_ledger_entries')->where('account_id', $account->id)
                ->where('payment_id', $adjustment->payment_id)->whereIn('kind', ['accrual', 'opening'])->lockForUpdate()->first();
            abort_unless($lot, 422, 'Historical receipt commission requires an explicitly reviewed baseline before automatic reversal.');
            $key = 'adjustment:'.$adjustment->id.':'.$lot->id;
            if (DB::table('commission_ledger_entries')->where('event_key', $key)->lockForUpdate()->first()) {
                return;
            }
            $refunded = DB::table('workflow_requests')->where('payment_id', $adjustment->payment_id)
                ->where('status', 'approved')->whereIn('kind', ['refund', 'receipt_reversal'])->lockForUpdate()->get()
                ->reduce(fn ($sum, $row) => $sum + CommissionMath::cents($row->amount), 0) - CommissionMath::cents($lot->precutover_refunds);
            $basis = CommissionMath::cents((string) $lot->receipt_cash_basis);
            $original = CommissionMath::cents($lot->earned_delta);
            abort_unless($refunded >= 0 && $refunded <= $basis && $basis > 0, 422, 'Receipt refund baseline is invalid.');
            $target = $refunded === $basis ? $original : CommissionMath::proportion($original, $refunded, $basis);
            $state = $this->lots($account->id)[$lot->id];
            $already = $original - $state['earned_delta'];
            $reversal = max(0, $target - $already);
            $approvalReversal = max(0, $state['approved_delta'] - ($state['earned_delta'] - $reversal));
            $version = DB::table('commission_policy_versions')->find($lot->version_id);
            $this->append($account, $version, 'reversal', $key, $actor, 'Approved '.$adjustment->kind.': reverse the linked receipt lot exactly once.',
                ['payment_id' => $lot->payment_id, 'source_entry_id' => $lot->id, 'workflow_request_id' => $adjustment->id,
                    'earned_delta' => -$reversal, 'approved_delta' => -$approvalReversal]);
        } elseif ($adjustment->kind === 'credit_note') {
            $key = 'credit:'.$adjustment->id;
            if (DB::table('commission_ledger_entries')->where('event_key', $key)->lockForUpdate()->first()) {
                return;
            }
            $version = $this->version($account);
            $balance = $this->balances($account->id);
            $cash = $this->cash($account->deal_id);
            $gross = CommissionMath::cents((string) DB::table('deals')->where('id', $account->deal_id)->value('amount'));
            $unearned = max(0, $balance['potential_delta'] - $balance['earned_delta']);
            $reduction = $gross - $cash['credits'] === $cash['net'] ? $unearned : min($unearned,
                CommissionMath::proportion(CommissionMath::cents($version->allocation_pool), CommissionMath::cents($adjustment->amount), max(1, CommissionMath::cents($version->allocation_cash_basis))));
            $this->append($account, $version, 'credit_ceiling', $key, $actor, 'Unpaid credit reduces unearned potential only; it is not a cash refund.',
                ['potential_delta' => -$reduction, 'workflow_request_id' => $adjustment->id]);
        }
        }, 3);
    }
}
