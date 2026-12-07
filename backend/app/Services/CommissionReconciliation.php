<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Read-only historical evidence, not an instruction to recognize or pay anything. */
class CommissionReconciliation
{
    public function report(): array
    {
        $rows = [];
        $counts = ['unpaid' => 0, 'partially_paid' => 0, 'fully_paid' => 0,
            'pending_commissions' => 0, 'approved_commissions' => 0, 'paid_commissions' => 0,
            'approved_refunds' => 0, 'approved_receipt_reversals' => 0];
        foreach (DB::table('deals')->orderBy('id')->get() as $deal) {
            $schedules = DB::table('payment_schedules')->where('deal_id', $deal->id)->pluck('id');
            $payments = DB::table('payments')->whereIn('payment_schedule_id', $schedules)->orderBy('id')->get();
            $adjustments = DB::table('workflow_requests')->where('deal_id', $deal->id)->where('status', 'approved')->orderBy('id')->get();
            $gross = 0;
            foreach ($payments as $payment) {
                $gross += CommissionMath::cents((string) $payment->amount);
            }
            $refunded = $credited = $recovered = 0;
            foreach ($adjustments as $adjustment) {
                $amount = CommissionMath::cents((string) ($adjustment->amount ?? '0'));
                if (in_array($adjustment->kind, ['refund', 'receipt_reversal'], true)) {
                    $refunded += $amount;
                    $counts[$adjustment->kind === 'refund' ? 'approved_refunds' : 'approved_receipt_reversals']++;
                }
                if ($adjustment->kind === 'credit_note') {
                    $credited += $amount;
                }
                if ($adjustment->kind === 'commission_recovery') {
                    $recovered += $amount;
                }
            }
            $net = $gross - $refunded;
            $obligation = CommissionMath::cents((string) $deal->amount) - $credited;
            $classification = $net <= 0 ? 'unpaid' : ($net >= $obligation ? 'fully_paid' : 'partially_paid');
            $counts[$classification]++;
            $commission = DB::table('commissions')->where('deal_id', $deal->id)->first();
            if ($commission && isset($counts[$commission->status.'_commissions'])) {
                $counts[$commission->status.'_commissions']++;
            }
            $evidence = ['deal' => (array) $deal, 'commission' => $commission ? (array) $commission : null,
                'payments' => $payments->map(fn ($row) => (array) $row)->all(),
                'adjustments' => $adjustments->map(fn ($row) => (array) $row)->all()];
            $rows[] = ['deal_id' => $deal->id, 'currency' => $deal->currency, 'classification' => $classification,
                'legacy_basis_rule' => $deal->base_price === null ? 'gross_amount_including_tax' : 'base_price_before_discount',
                'stored_commission' => $commission ? ['id' => $commission->id, 'salesperson_id' => $commission->salesperson_id,
                    'amount' => $commission->amount, 'status' => $commission->status] : null,
                'gross_receipts' => CommissionMath::money($gross), 'refunds_and_reversals' => CommissionMath::money($refunded),
                'net_receipts' => CommissionMath::money($net), 'approved_credits' => CommissionMath::money($credited),
                'outstanding_customer_balance' => CommissionMath::money($obligation - $net),
                'historical_commission_recoveries' => CommissionMath::money($recovered),
                'receipt_ids' => $payments->pluck('id')->all(), 'approved_adjustment_ids' => $adjustments->pluck('id')->all(),
                'snapshot_sha256' => hash('sha256', json_encode($evidence, JSON_THROW_ON_ERROR))];
        }

        return ['generated_at' => now()->toIso8601String(), 'read_only' => true, 'historical_recognition_performed' => false,
            'counts' => $counts, 'deals' => $rows,
            'report_sha256' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR))];
    }
}
