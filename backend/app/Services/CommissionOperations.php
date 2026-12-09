<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Two-person financial commands; no command ever changes base salary. */
class CommissionOperations
{
    public const KINDS = ['approve', 'payout', 'recovery', 'offset', 'attribution', 'activate', 'historical_baseline'];

    public function __construct(private CommissionLedger $ledger, private CommissionAccess $access) {}

    private function gate(string $kind, object $user, bool $review = false): void
    {
        abort_unless($this->ledger->enabled() && app(PermissionPolicy::class)->enabled(), 503, 'Payment-linked commission operations are inactive.');
        $permission = $review ? 'review' : match ($kind) {
            'payout' => 'pay', 'recovery', 'offset' => 'recover',
            'attribution', 'activate', 'historical_baseline' => 'adjust', default => 'request',
        };
        $this->access->permission('ledger.'.$permission, $user);
        if (in_array($kind, ['payout', 'recovery', 'offset'], true)) {
            abort_unless(config('commission_ledger.payouts_enabled'), 503, 'Live commission settlement is not activated; policy and historical reconciliation require review.');
        }
        if ($kind === 'historical_baseline') {
            abort_unless(config('commission_ledger.historical_baselines_enabled'), 503, 'Historical recognition requires separate explicit activation.');
        }
        if ($kind === 'activate') {
            abort_unless(config('commission_ledger.new_deals_enabled'), 503, 'New-deal accrual activation requires calculation policy review.');
        }
    }

    public function request(array $input, object $user): array
    {
        $allowed = ['kind', 'account_id', 'commission_id', 'salesperson_id', 'amount', 'target_account_id',
            'new_salesperson_id', 'idempotency_key', 'reason', 'method', 'reference', 'paid_date', 'snapshot_sha256', 'baseline_lots'];
        abort_if(array_diff(array_keys($input), $allowed), 422, 'Unsupported financial command fields.');
        $v = Validator::make($input, [
            'kind' => ['required', Rule::in(self::KINDS)], 'account_id' => 'nullable|integer|min:1',
            'commission_id' => 'nullable|integer|min:1', 'salesperson_id' => 'required|integer|exists:users,id',
            'amount' => 'nullable|numeric|decimal:0,2|min:0.01|max:9999999999999.99',
            'target_account_id' => 'nullable|integer|min:1', 'new_salesperson_id' => 'nullable|integer|exists:users,id',
            'idempotency_key' => 'required|uuid', 'reason' => 'required|string|min:8|max:5000',
            'method' => ['nullable', Rule::in(['bank_transfer', 'cash', 'card', 'cheque'])],
            'reference' => 'nullable|string|min:3|max:255', 'paid_date' => 'nullable|date_format:Y-m-d',
            'snapshot_sha256' => 'nullable|regex:/^[a-f0-9]{64}$/D', 'baseline_lots' => 'nullable|array|max:1000',
            'baseline_lots.*' => 'array:payment_id,earned,approved,paid,recovered',
            'baseline_lots.*.payment_id' => 'required|integer|distinct|exists:payments,id',
            'baseline_lots.*.earned' => 'required|numeric|min:0|decimal:0,2|max:9999999999999.99',
            'baseline_lots.*.approved' => 'required|numeric|min:0|decimal:0,2|max:9999999999999.99',
            'baseline_lots.*.paid' => 'required|numeric|min:0|decimal:0,2|max:9999999999999.99',
            'baseline_lots.*.recovered' => 'required|numeric|min:0|decimal:0,2|max:9999999999999.99',
        ])->validate();
        foreach (['account_id', 'commission_id', 'salesperson_id', 'target_account_id', 'new_salesperson_id'] as $field) {
            if (isset($v[$field])) $v[$field] = (int) $v[$field];
        }
        if (isset($v['baseline_lots'])) foreach ($v['baseline_lots'] as &$lot) $lot['payment_id'] = (int) $lot['payment_id'];
        unset($lot);
        $this->gate($v['kind'], $user);
        if ($v['kind'] === 'historical_baseline') {
            abort_unless(!empty($v['commission_id']) && !empty($v['snapshot_sha256']) && array_key_exists('baseline_lots', $v), 422, 'An explicit historical receipt allocation and reconciliation hash are required.');
            $commission = $this->access->commissions($user)->where('commissions.id', $v['commission_id'])->firstOrFail();
            $dealId = $commission->deal_id;
        } else {
            abort_unless(!empty($v['account_id']), 422, 'Choose an authorized commission account.');
            $account = $this->access->account($v['account_id'], $user);
            $dealId = $account->deal_id;
        }
        if (isset($v['target_account_id'])) {
            $this->access->account($v['target_account_id'], $user);
        }
        $hash = hash('sha256', json_encode(['actor' => $user->id, ...$v], JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($v, $user, $dealId, $hash) {
            $dealIds = [$dealId];
            if (!empty($v['target_account_id'])) {
                $dealIds[] = DB::table('commission_accounts')->where('id', $v['target_account_id'])->value('deal_id');
            }
            DB::table('deals')->whereIn('id', $dealIds)->orderBy('id')->lockForUpdate()->get();
            $prior = DB::table('commission_actions')->where('idempotency_key', $v['idempotency_key'])->lockForUpdate()->first();
            if ($prior) {
                abort_unless($prior->requested_by === $user->id && hash_equals($prior->request_sha256, $hash), 409, 'Idempotency key has a different financial command.');
                return $this->present($prior);
            }
            $account = $this->ledger->account($dealId, true);
            if (isset($v['paid_date'])) { abort_unless($v['paid_date'] <= now(($account?->recognition_mode === 'cleared_sales'||($account&&app(AccountingHistoricalCommissions::class)->profile($account->id))) ? 'Africa/Cairo' : null)->toDateString(), 422, 'An actual settlement cannot be in the future.'); }
            if ($account) { app(AccountingCommissionBridge::class)->guard($account, $v['kind']); }
            $payload = $v;
            $currency = DB::table('deals')->where('id', $dealId)->value('currency');
            if ($v['kind'] !== 'historical_baseline') {
                abort_unless($account && $account->id === (int) $v['account_id'], 409);
                $payload['policy_version'] = $account->current_version;
                if (in_array($v['kind'], ['activate', 'attribution'], true)) abort_unless($this->ledger->version($account)->salesperson_id === (int) $v['salesperson_id'], 422, 'The reviewed subject must match the approved policy attribution.');
                if (in_array($v['kind'], ['approve', 'payout', 'recovery', 'offset'], true)) {
                    abort_unless($account->status === 'active' && isset($v['amount']), 422, 'Choose a positive amount on an active account.');
                    $amount = CommissionMath::cents((string) $v['amount']);
                    $payload['allocations'] = $this->allocate($account->id, $v['salesperson_id'], $v['kind'] === 'approve' ? 'awaiting' : ($v['kind'] === 'payout' ? 'payable' : 'clawback'), $amount);
                    if ($v['kind'] === 'offset') {
                        abort_unless(!empty($v['target_account_id']) && $v['target_account_id'] !== $account->id, 422, 'Choose a distinct future commission account.');
                        $target = DB::table('commission_accounts')->where('id', $v['target_account_id'])->lockForUpdate()->firstOrFail();
                        app(AccountingCommissionBridge::class)->guard($target, 'offset');
                        abort_unless($target->status === 'active' && $target->currency === $currency, 422, 'An offset must stay within one currency.');
                        $payload['target_version'] = $target->current_version;
                        $payload['target_allocations'] = $this->allocate($target->id, $v['salesperson_id'], 'payable', $amount);
                    }
                }
            }
            if (in_array($v['kind'], ['payout', 'recovery'], true)) {
                abort_unless(isset($v['method'], $v['reference'], $v['paid_date']), 422, 'A verified settlement date, method and unique reference are required.');
            }
            if ($v['kind'] === 'attribution') {
                abort_unless($account && $account->status === 'active', 422, 'Activate or explicitly baseline the account before a future attribution revision.');
                abort_unless(!empty($v['new_salesperson_id']) && DB::table('users')->where('id', $v['new_salesperson_id'])->where('status', 'active')->whereIn('role', ['sales', 'management', 'super_admin'])->exists(), 422, 'Choose an active approved sales identity.');
            }
            if ($v['kind'] === 'historical_baseline') {
                $row = $this->validateBaseline($dealId, $payload);
                $payload['opening_adjustment_ids'] = $row['approved_adjustment_ids'];
            }
            $id = (string) Str::uuid();
            $referenceKey = in_array($v['kind'], ['payout', 'recovery'], true)
                ? hash('sha256', $currency.'|'.$v['method'].'|'.mb_strtoupper(trim($v['reference']), 'UTF-8')) : null;
            abort_if($referenceKey && DB::table('commission_actions')->where('reference_key', $referenceKey)->exists(), 409, 'This settlement reference already belongs to a financial command.');
            if($referenceKey)app(AccountingPayroll::class)->guardNativeReference($currency,$v['reference'],$v['method']);
            DB::table('commission_actions')->insert(['id' => $id, 'deal_id' => $dealId, 'account_id' => $account?->id,
                'target_account_id' => $v['target_account_id'] ?? null, 'salesperson_id' => $v['salesperson_id'],
                'kind' => $v['kind'], 'amount' => isset($v['amount']) ? CommissionMath::money(CommissionMath::cents((string) $v['amount'])) : null,
                'currency' => $currency, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'reason' => $v['reason'],
                'idempotency_key' => $v['idempotency_key'], 'request_sha256' => $hash, 'reference_key' => $referenceKey,
                'requested_by' => $user->id, 'created_at' => now()]);
            if($referenceKey)app(AccountingPayroll::class)->claimNative($id,$referenceKey,$currency,$v['method']);
            app(CrmService::class)->audit('commissions', $account?->commission_id ?? $v['commission_id'], 'ledger_requested', $user->id, null, ['command' => $id, 'kind' => $v['kind']]);
            return $this->present(DB::table('commission_actions')->find($id));
        }, 3);
    }

    private function allocate(int $account, int $employee, string $field, int $amount): array
    {
        $parts = [];
        foreach ($this->ledger->lots($account, $employee) as $id => $lot) {
            $take = min($amount, $lot[$field]);
            if ($take > 0) {
                $parts[(string) $id] = CommissionMath::money($take);
                $amount -= $take;
            }
        }
        abort_unless($amount === 0, 422, 'Requested amount exceeds the authorized earned/approved or clawback balance.');
        return $parts;
    }

    public function review(string $id, array $input, object $user): array
    {
        abort_if(array_diff(array_keys($input), ['decision', 'review_note']), 422);
        $v = Validator::make($input, ['decision' => ['required', Rule::in(['approved', 'rejected'])], 'review_note' => 'required|string|min:8|max:5000'])->validate();
        $seed = DB::table('commission_actions')->find($id);
        abort_unless($seed, 404);
        $this->gate($seed->kind, $user, true);
        if ($seed->account_id) {
            $this->access->account($seed->account_id, $user);
        } else {
            $this->access->commissions($user)->where('deal_id', $seed->deal_id)->firstOrFail();
        }
        if ($seed->target_account_id) {
            $this->access->account($seed->target_account_id, $user);
        }
        return DB::transaction(function () use ($seed, $v, $user) {
            $dealIds = [$seed->deal_id];
            if ($seed->target_account_id) {
                $dealIds[] = DB::table('commission_accounts')->where('id', $seed->target_account_id)->value('deal_id');
            }
            DB::table('deals')->whereIn('id', $dealIds)->orderBy('id')->lockForUpdate()->get();
            $action = DB::table('commission_actions')->where('id', $seed->id)->lockForUpdate()->firstOrFail();
            if ($action->status !== 'pending') {
                abort_unless($action->status === $v['decision'] && $action->reviewed_by === $user->id && $action->review_note === $v['review_note'], 409, 'This financial command was already reviewed.');
                return $this->present($action);
            }
            $payload = json_decode($action->payload, true, flags: JSON_THROW_ON_ERROR);
            abort_if($action->requested_by === $user->id || $action->salesperson_id === $user->id
                || (int) ($payload['new_salesperson_id'] ?? 0) === (int) $user->id, 403, 'Independent review is required; do not approve your own compensation.');
            $account = $this->ledger->account($action->deal_id, true);
            if ($v['decision'] === 'approved') {
                if ($action->kind === 'historical_baseline') {
                    $this->validateBaseline($action->deal_id, $payload);
                    $account = $this->baseline($action, $payload, $user);
                } else {
                    abort_unless($account && $account->current_version === $payload['policy_version'], 409, 'Commission policy changed; request a newly reviewed command.');
                    if ($action->kind === 'activate') {
                        abort_unless($account->status === 'inactive' && !$this->hasReceipts($action->deal_id), 422, 'Previously collected cash requires explicit baseline recognition, not automatic activation.');
                        DB::table('commission_accounts')->where('id', $account->id)->update(['status' => 'active']);
                    } elseif ($action->kind === 'attribution') {
                        abort_unless($account->status === 'active', 409, 'Attribution requires an active reviewed account.');
                        abort_unless(DB::table('users')->where('id', $payload['new_salesperson_id'])->where('status', 'active')->whereIn('role', ['sales', 'management', 'super_admin'])->lockForUpdate()->first(), 409, 'Future attribution identity changed; obtain a new review.');
                        $this->ledger->createVersion($account, DB::table('deals')->find($action->deal_id), $user->id,
                            'Reviewed future-only attribution: '.$action->reason, null, $payload['new_salesperson_id']);
                    } else {
                        $this->settle($action, $payload, $account, $user);
                    }
                }
            }
            DB::table('commission_actions')->where('id', $action->id)->update(['account_id' => $account?->id, 'status' => $v['decision'], 'reviewed_by' => $user->id, 'review_note' => $v['review_note'], 'reviewed_at' => now()]);
            app(CrmService::class)->audit('commissions', $account?->commission_id ?? $payload['commission_id'], 'ledger_'.$v['decision'], $user->id, null, ['command' => $action->id, 'kind' => $action->kind]);
            return $this->present(DB::table('commission_actions')->find($action->id));
        }, 3);
    }

    private function settle(object $action, array $payload, object $account, object $user): void
    {
        abort_unless($account->status === 'active', 422, 'Commission account is inactive.');
        $field = $action->kind === 'approve' ? 'awaiting' : ($action->kind === 'payout' ? 'payable' : 'clawback');
        app(AccountingCommissionBridge::class)->guard($account, $action->kind);
        $this->postAllocations($action, $payload['allocations'], $account, $user, $field, match ($action->kind) {
            'approve' => 'approved_delta', 'payout' => 'cash_paid_delta', 'recovery' => 'cash_recovered_delta', 'offset' => 'offset_recovered_delta',
        });
        if ($action->kind === 'offset') {
            $target = DB::table('commission_accounts')->where('id', $action->target_account_id)->lockForUpdate()->firstOrFail();
            app(AccountingCommissionBridge::class)->guard($target, 'offset');
            abort_unless($target->status === 'active' && $target->currency === $account->currency && $target->current_version === $payload['target_version'], 409, 'Future offset authority changed.');
            $this->postAllocations($action, $payload['target_allocations'], $target, $user, 'payable', 'offset_paid_delta');
        }
    }

    private function postAllocations(object $action, array $allocations, object $account, object $user, string $balance, string $delta): void
    {
        $lots = $this->ledger->lots($account->id, $action->salesperson_id);
        foreach ($allocations as $id => $amount) {
            $value = CommissionMath::cents($amount);
            abort_unless(isset($lots[$id]) && $lots[$id][$balance] >= $value, 409, 'A referenced receipt lot changed; obtain a new review.');
            $lot = $lots[$id]['entry'];
            $date = json_decode($action->payload, true)['paid_date'] ?? now(($account->recognition_mode === 'cleared_sales'||app(AccountingHistoricalCommissions::class)->profile($account->id)) ? 'Africa/Cairo' : null)->toDateString();
            abort_unless($date >= $lot->effective_date, 422, 'A settlement cannot predate its authoritative earning receipt.');
            $version = DB::table('commission_policy_versions')->find($lot->version_id);
            $this->ledger->append($account, $version, $action->kind, 'action:'.$action->id.':'.$delta.':'.$id,
                $user->id, $action->reason, [$delta => $value, 'source_entry_id' => $lot->id, 'payment_id' => $lot->payment_id,
                    'action_id' => $action->id, 'effective_date' => $date,
                    'approved_at' => now(), 'paid_at' => in_array($delta, ['cash_paid_delta', 'offset_paid_delta'], true) ? now() : null]);
        }
    }

    private function hasReceipts(int $deal): bool
    {
        return DB::table('payments')->whereIn('payment_schedule_id', DB::table('payment_schedules')->where('deal_id', $deal)->select('id'))->exists();
    }

    private function validateBaseline(int $deal, array $payload): array
    {
        $report = app(CommissionReconciliation::class)->report();
        $row = collect($report['deals'])->firstWhere('deal_id', $deal);
        abort_unless($row && hash_equals($row['snapshot_sha256'], $payload['snapshot_sha256']), 409, 'Historical sources changed; reconcile again before recognition.');
        $commission = DB::table('commissions')->find($payload['commission_id']);
        abort_unless($commission && $commission->deal_id === $deal && $commission->salesperson_id === $payload['salesperson_id'], 422, 'Original historical attribution must be preserved.');
        $account = $this->ledger->account($deal, true);
        if ($account) abort_unless($this->ledger->version($account)->salesperson_id === $commission->salesperson_id, 422, 'Opening recognition must preserve the original compensation attribution.');
        abort_if($account && ($account->status !== 'inactive' || DB::table('commission_ledger_entries')->where('account_id', $account->id)->whereIn('kind', ['accrual', 'opening'])->exists()), 422, 'This history was already recognized.');
        $provided = array_column($payload['baseline_lots'], 'payment_id');
        $expected = $row['receipt_ids'];sort($provided);sort($expected);
        abort_unless($provided === $expected, 422, 'Explicit opening allocations must cover exactly the original receipts.');
        $totals = ['earned' => 0, 'approved' => 0, 'paid' => 0, 'recovered' => 0];
        foreach ($payload['baseline_lots'] as $lot) {
            foreach (array_keys($totals) as $key) {
                $totals[$key] += CommissionMath::cents((string) $lot[$key]);
            }
            abort_unless(CommissionMath::cents((string) $lot['approved']) <= CommissionMath::cents((string) $lot['earned'])
                && CommissionMath::cents((string) $lot['recovered']) <= CommissionMath::cents((string) $lot['paid']), 422, 'Invalid historical lot balances.');
        }
        $ceiling = $account ? $this->ledger->balances($account->id)['potential_delta'] : CommissionMath::cents($commission->amount);
        $gross = CommissionMath::cents((string) DB::table('deals')->where('id', $deal)->value('amount'));
        // Legacy full-payment approval used the obligation AFTER approved credits.
        // Preserve that entitlement; an unpaid credit must not manufacture clawback.
        $obligation = $gross - CommissionMath::cents($row['approved_credits']);
        $recognizable = $obligation > 0 ? CommissionMath::proportion($ceiling, CommissionMath::cents($row['net_receipts']), $obligation) : 0;
        abort_unless($totals['earned'] <= $ceiling && $totals['earned'] <= $recognizable
            && $totals['paid'] === ($commission->status === 'paid' ? CommissionMath::cents($commission->amount) : 0)
            && $totals['recovered'] === CommissionMath::cents($row['historical_commission_recoveries']), 422, 'Opening balances must reconcile collected cash and the original paid/recovered records.');
        return $row;
    }

    private function baseline(object $action, array $payload, object $user): object
    {
        $row = $this->validateBaseline($action->deal_id, $payload);
        $deal = DB::table('deals')->find($action->deal_id);
        $commission = DB::table('commissions')->find($payload['commission_id']);
        $account = $this->ledger->account($deal->id, true);
        $terms = $account ? $this->ledger->version($account) : null;
        $historical = ['gross' => CommissionMath::cents($deal->amount),
            'net' => $terms ? CommissionMath::cents($terms->commissionable_basis) : CommissionMath::cents((string) ($deal->base_price ?? $deal->amount)),
            'vat' => $terms ? CommissionMath::cents($terms->vat) : 0,
            'rate' => $terms?->rate ?? (string) $deal->commission_percentage,
            'ceiling' => $account ? $this->ledger->balances($account->id)['potential_delta'] : CommissionMath::cents($commission->amount),
            'basis_rule' => $terms?->basis_rule ?? $row['legacy_basis_rule']];
        if (!$account) {
            $id = DB::table('commission_accounts')->insertGetId(['deal_id' => $deal->id, 'commission_id' => $commission->id,
                'original_salesperson_id' => $commission->salesperson_id, 'currency' => $deal->currency,
                'recognition_mode' => 'historical_baseline', 'status' => 'inactive', 'created_by' => $user->id, 'created_at' => now()]);
            $account = DB::table('commission_accounts')->find($id);
            $this->ledger->createVersion($account, $deal, $user->id, 'Explicit historical policy baseline: '.$action->reason, null, null, $historical);
        }
        $version = $this->ledger->version($account);
        foreach ($payload['baseline_lots'] as $lot) {
            $payment = DB::table('payments')->find($lot['payment_id']);
            $refunds = CommissionMath::cents((string) DB::table('workflow_requests')->where('payment_id', $payment->id)
                ->where('status', 'approved')->whereIn('kind', ['refund', 'receipt_reversal'])->sum('amount'));
            $this->ledger->append($account, $version, 'opening', 'baseline:'.$action->id.':'.$payment->id, $user->id,
                'Reviewed opening recognition, NOT a new receipt or payout: '.$action->reason,
                ['action_id' => $action->id, 'payment_id' => $payment->id,
                    'earned_delta' => CommissionMath::cents((string) $lot['earned']), 'approved_delta' => CommissionMath::cents((string) $lot['approved']),
                    'cash_paid_delta' => CommissionMath::cents((string) $lot['paid']), 'cash_recovered_delta' => CommissionMath::cents((string) $lot['recovered']),
                    'receipt_cash_basis' => CommissionMath::cents($payment->amount) - $refunds, 'precutover_refunds' => $refunds, 'approved_at' => now()]);
        }
        DB::table('commission_accounts')->where('id', $account->id)->update(['status' => 'active', 'recognition_mode' => 'historical_baseline',
            'legacy_snapshot_sha256' => $row['snapshot_sha256'], 'cutover_payment_id' => max([0, ...$row['receipt_ids']]),
            'cutover_adjustment_id' => max([0, ...$row['approved_adjustment_ids']])]);
        $account = DB::table('commission_accounts')->find($account->id);
        $this->ledger->createVersion($account, $deal, $user->id, 'Prospective remainder after explicit opening balances.', null, null, $historical);
        return $account;
    }

    public function present(object $action): array
    {
        $payload = json_decode($action->payload, true, flags: JSON_THROW_ON_ERROR);
        $details = array_intersect_key($payload, array_flip(['method', 'reference', 'paid_date', 'allocations', 'target_account_id',
            'target_allocations', 'policy_version', 'target_version', 'new_salesperson_id', 'snapshot_sha256', 'baseline_lots']));
        return ['id' => $action->id, 'account_id' => $action->account_id, 'kind' => $action->kind, 'amount' => $action->amount,
            'currency' => $action->currency, 'salesperson_id' => $action->salesperson_id, 'status' => $action->status,
            'reason' => $action->reason, 'requested_by' => $action->requested_by, 'reviewed_by' => $action->reviewed_by,
            'review_note' => $action->review_note, 'created_at' => $action->created_at, 'reviewed_at' => $action->reviewed_at, 'details' => $details];
    }
}
