<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Schema};

/** Cash returned to customers, on already-authorized deals only. */
final class ReportedCashReturns
{
    public function forDeals(Collection $dealIds, ?string $from = null, ?string $through = null): Collection
    {
        if ($dealIds->isEmpty()) {
            return collect();
        }

        $enrollments = Schema::hasTable('accounting_sales_refunds')
            ? DB::table('accounting_sales_enrollments')->whereIn('deal_id', $dealIds)
                ->where('status', 'approved')->pluck('deal_id', 'id')
            : collect();

        // Approved opening adjustments have both a CRM record and an adopted
        // ledger source. Mirror the same source choice as WorkflowService::received.
        $legacy = DB::table('workflow_requests')
            ->whereIn('deal_id', $dealIds->diff($enrollments))
            ->where('status', 'approved')->whereIn('kind', ['refund', 'receipt_reversal'])
            ->when($from, fn ($q) => $q->where('reviewed_at', '>=', $from.' 00:00:00'))
            ->when($through, fn ($q) => $q->where('reviewed_at', '<=', $through.' 23:59:59'))
            ->get(['id', 'deal_id', 'amount', 'kind', 'reviewed_at'])
            ->map(fn ($row) => [
                'id' => 'correction-'.$row->id, 'deal_id' => $row->deal_id,
                'minor' => CommissionMath::cents((string) $row->amount),
                'paid_date' => substr($row->reviewed_at, 0, 10), 'name' => $row->kind.' #'.$row->id,
            ]);

        if ($enrollments->isEmpty()) {
            return $legacy;
        }

        foreach (['refund' => 'executed_on', 'chargeback' => 'reversed_on'] as $kind => $date) {
            $table = 'accounting_sales_'.$kind.'s';
            if (!Schema::hasTable($table)) {
                continue;
            }
            $rows = DB::table($table.' as r')->whereIn('r.enrollment_id', $enrollments->keys())
                ->where('r.status', 'confirmed')
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('accounting_outbox as o')
                    ->whereColumn('o.journal_id', 'r.journal_id'))
                ->when($from, fn ($q) => $q->where('r.'.$date, '>=', $from))
                ->when($through, fn ($q) => $q->where('r.'.$date, '<=', $through))
                ->get(['r.id', 'r.enrollment_id', 'r.gross_minor', 'r.'.$date.' as paid_date']);
            foreach ($rows as $row) {
                $legacy->push([
                    'id' => $kind.'-'.$row->id, 'deal_id' => $enrollments[$row->enrollment_id],
                    'minor' => (int) $row->gross_minor, 'paid_date' => $row->paid_date,
                    'name' => ucfirst($kind).' #'.$row->id,
                ]);
            }
        }
        return $legacy;
    }
}
