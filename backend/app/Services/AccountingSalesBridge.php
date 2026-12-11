<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** CRM remains authoritative. Reconciliation is not invoice issuance or cash confirmation. */
class AccountingSalesBridge
{
    public function preview(int $entity, int $deal, object $actor): array
    {
        app(AccountingLedger::class)->entity($entity, $actor);
        foreach (['deals.view', 'invoices.view', 'payments.view', 'financial.fields.view'] as $permission) {
            app(PermissionPolicy::class)->authorize($permission, $actor);
        }
        $d = app(RecordAccess::class)->query('deals', $actor)->where('id', $deal)->first();
        abort_unless($d, 404);
        if ($actor->role !== 'super_admin' && !$actor->all_exhibitions) {
            abort_unless(DB::table('exhibition_user')->where('user_id', $actor->id)->where('exhibition_id', $d->exhibition_id)->exists(), 404);
        }
        $invoices = DB::table('invoices')->where('deal_id', $deal)->orderBy('id')->get(['id', 'name', 'due_date']);
        $schedules = DB::table('payment_schedules')->where('deal_id', $deal)->orderBy('id')->get(['id', 'name', 'amount', 'due_date']);
        $payments = DB::table('payments')->whereIn('payment_schedule_id', $schedules->pluck('id'))->orderBy('id')
            ->get(['id', 'name', 'payment_schedule_id', 'amount', 'paid_date', 'method']);
        $adjustments = DB::table('workflow_requests')->where('deal_id', $deal)->where('status', 'approved')
            ->whereIn('kind', ['refund', 'receipt_reversal', 'credit_note'])->orderBy('id')->get(['id', 'kind', 'amount', 'payment_id', 'payment_schedule_id']);
        $blockers = ['Internal invoice references have no immutable issued-document state; they are not additive whole-deal invoices.',
            'Recorded payments have no authoritative cleared-payment state; approval is not executed refund settlement.',
            'Source enrollment, approved control mappings, allocations and cutover reconciliation are required before GL posting.'];
        $terms = null;
        try { $terms = CommissionMath::terms($d); }
        catch (\InvalidArgumentException $e) { $blockers[] = 'Negotiated price components do not reconcile; review the authoritative deal.'; }
        if ($d->currency !== 'EGP') { $blockers[] = 'Foreign-currency source requires approved exchange-rate and functional-currency allocation.'; }
        $sum = fn ($rows) => (string) $rows->reduce(fn ($total, $row) => $total->plus((string) $row->amount), \Brick\Math\BigDecimal::zero())->toScale(2);
        $source = ['deal' => ['id' => $d->id, 'name' => $d->name, 'client_id' => $d->client_id, 'exhibition_id' => $d->exhibition_id,
            'status' => $d->status, 'currency' => $d->currency, 'gross' => (string) $d->amount,
            'base_price' => $d->base_price, 'discount_percentage' => $d->discount_percentage, 'tax_percentage' => $d->tax_percentage],
            'contract' => $terms ? ['net' => CommissionMath::money($terms['net']), 'vat' => CommissionMath::money($terms['vat']), 'gross' => CommissionMath::money($terms['gross'])] : null,
            'invoice_references' => $invoices->all(), 'schedules' => $schedules->all(), 'recorded_payments' => $payments->all(), 'legacy_approved_adjustments' => $adjustments->all(),
            'scheduled_total' => $sum($schedules), 'recorded_payment_total' => $sum($payments)];
        return ['source' => $source, 'source_sha256' => hash('sha256', json_encode($source, JSON_THROW_ON_ERROR)),
            'posting_supported' => false, 'basis' => 'Read-only sales reconciliation; recorded payments are not confirmed collections and invoice references are not issued fiscal invoices.',
            'blockers' => $blockers];
    }

    public function capture(int $entity, int $deal, string $expectedHash, object $actor): int
    {
        app(AccountingLedger::class)->entity($entity, $actor, 'prepare');
        return DB::transaction(function () use ($entity, $deal, $expectedHash, $actor) {
            DB::table('accounting_entities')->where('id', $entity)->lockForUpdate()->first();
            if ($actor->role !== 'super_admin') {
                abort_unless(DB::table('accounting_entity_memberships')->where('entity_id', $entity)->where('user_id', $actor->id)->lockForUpdate()->first(), 404);
            }
            // CRM writes already serialize pricing and receipts on this deal row.
            abort_unless(DB::table('deals')->where('id', $deal)->lockForUpdate()->first(), 404);
            $preview = $this->preview($entity, $deal, $actor);
            abort_unless(hash_equals($preview['source_sha256'], $expectedHash), 409, 'Sales sources changed; reload before saving the review snapshot.');
            $prior = DB::table('accounting_sales_snapshots')->where('entity_id', $entity)->where('deal_id', $deal)
                ->where('source_sha256', $expectedHash)->lockForUpdate()->first();
            if ($prior) { return $prior->id; }
            $id = DB::table('accounting_sales_snapshots')->insertGetId(['entity_id' => $entity, 'deal_id' => $deal,
                'source_sha256' => $expectedHash, 'payload' => json_encode($preview, JSON_THROW_ON_ERROR), 'created_by' => $actor->id, 'created_at' => now()]);
            DB::table('accounting_audit_events')->insert(['entity_id' => $entity, 'actor_id' => $actor->id, 'action' => 'sales.snapshot_captured',
                'record_id' => $id, 'payload' => json_encode(['deal_id' => $deal, 'source_sha256' => $expectedHash, 'gl_posted' => false]), 'created_at' => now()]);
            return $id;
        });
    }
}
