<?php
namespace App\Services;

use Illuminate\Support\Facades\{DB, Schema};

/** Additive consideration; the original contract and issued invoice are never rewritten. */
class AccountingDebitNotes extends AccountingSalesPosting
{
    public function available(): bool
    {
        return config('accounting.debit_notes_enabled') && app(AccountingSalesAdjustments::class)->adjustmentsEnabled()
            && Schema::hasTable('accounting_sales_debit_notes');
    }

    public function rows(int $en): \Illuminate\Support\Collection
    {
        if (!Schema::hasTable('accounting_sales_debit_notes')) return collect();
        return DB::table('accounting_sales_debit_notes')->where('enrollment_id', $en)->where('status', '<>', 'voided')
            ->orderBy('id')->when(DB::transactionLevel()>0, fn($q)=>$q->lockForUpdate())->get();
    }

    public function additions(int $en): array
    {
        $out=['gross'=>0,'net'=>0,'vat'=>0];
        foreach ($this->rows($en) as $r) if ($this->postedSource('debit_note', $r->id)) {
            foreach (array_keys($out) as $k) $out[$k]+=(int)$r->{$k.'_minor'};
        }
        return $out;
    }

    public function writable(int $en): bool { return $this->rows($en)->isEmpty() || $this->available(); }

    public function accountWritable(int $account): bool
    {
        if(!Schema::hasTable('accounting_sales_debit_notes'))return true;
        $deal=DB::table('commission_accounts')->where('id',$account)->value('deal_id');
        $en=DB::table('accounting_sales_enrollments')->where('deal_id',$deal)->where('status','approved')->value('id');
        return !$en||$this->writable($en);
    }

    public function guard(int $en, ?int $own=null): void
    {
        $rows=$this->rows($en);
        abort_unless($rows->isEmpty() || $this->available(),503,'Supplementary debit continuity is disabled.');
        foreach ($rows as $r) abort_unless((int)$r->id===$own || $this->postedSource('debit_note',$r->id),409,
            'Post or independently void the pending supplementary debit before another source change.');
    }

    public function gross(int $deal): int
    {
        $batch=FinancialSnapshot::get();
        if(FinancialSnapshot::reading()&&isset($batch['consideration'][$deal]))return $batch['consideration'][$deal];
        $gross=CommissionMath::cents((string)DB::table('deals')->where('id',$deal)->value('amount'));
        if (!Schema::hasTable('accounting_sales_debit_notes')) return $gross;
        $en=DB::table('accounting_sales_enrollments')->where('deal_id',$deal)->where('status','approved')->value('id');
        return $gross+($en?$this->additions($en)['gross']:0);
    }

    public function terms(object $deal): array
    {
        $terms=CommissionMath::terms($deal);
        if (!Schema::hasTable('accounting_sales_debit_notes')) return $terms;
        $en=DB::table('accounting_sales_enrollments')->where('deal_id',$deal->id)->where('status','approved')->value('id');
        if ($en) foreach ($this->additions($en) as $k=>$v) $terms[$k]+=$v;
        return $terms;
    }

    public function guardCash(int $deal, ?string $date=null): void
    {
        if (!Schema::hasTable('accounting_sales_debit_notes')) return;
        $en=DB::table('accounting_sales_enrollments')->where('deal_id',$deal)->where('status','approved')->value('id');
        if (!$en || $this->rows($en)->isEmpty()) return;
        $this->guard($en);
        foreach ($this->rows($en) as $r) if ($date) abort_unless($date >= $r->document_date,422,'New cash cannot precede supplementary consideration.');
        $a=DB::table('commission_accounts')->where('deal_id',$deal)->lockForUpdate()->first();
        if ($a) {
            $v=app(CommissionLedger::class)->version($a);
            abort_unless(CommissionMath::cents($v->gross_contract)===$this->gross($deal),409,
                'Independently approve a future commission policy for the posted supplementary consideration before recording or clearing new cash.');
        }
    }

    public function plan(int $entity, object $en, object $r, object $actor): array
    {
        abort_unless($this->available(),503,'Supplementary debit documents are disabled.');
        $this->guard($en->id,$r->id??null);
        abort_if(DB::table('accounting_sales_debit_notes')->where('entity_id',$entity)->where('debit_reference',$r->debit_reference)
            ->where('status','<>','voided')->when(isset($r->id),fn($q)=>$q->where('id','<>',$r->id))->lockForUpdate()->exists(),409,
            'This supplementary document reference is already retained.');
        $invoice=$this->row('invoices',$entity,$r->invoice_id,$actor);
        abort_unless((int)$invoice->enrollment_id===(int)$en->id && $this->postedSource('invoice',$invoice->id),422,'Link a posted original invoice in this enrollment.');
        abort_unless($r->document_date >= max($invoice->document_date,$en->starts_on) && $r->accounting_date>=max($r->document_date,$invoice->accounting_date)
            && $r->accounting_date<=now('Africa/Cairo')->toDateString(),422,'Supplementary consideration cannot precede issue/cutover or use a future date.');
        abort_unless($r->gross_minor>0,422,'Supplementary consideration must be positive.');
        $a=DB::table('commission_accounts')->where('deal_id',$en->deal_id)->lockForUpdate()->first();
        if ($a) {
            $h=app(AccountingHistoricalCommissions::class)->profile($a->id);
            $s=DB::table('accounting_sales_commission_profiles')->where('commission_account_id',$a->id)->where('status','approved')->lockForUpdate()->first();
            abort_unless(($s&&(int)$s->enrollment_id===(int)$en->id)||($h&&app(AccountingJointOpening::class)->enrollment($en->id)),422,
                'An enrolled source-owned commission authority is required; legacy receipt recognition cannot be bypassed.');
            abort_unless(app(AccountingProspectivePolicies::class)->available(),503,'Future commission review must be available before issuing supplementary consideration.');
        }
        foreach (['invoices'=>'invoice','clearings'=>'clearing','allocations'=>'allocation','credit_notes'=>'credit_note','refunds'=>'refund','chargebacks'=>'chargeback','refund_authorizations'=>'refund_authorization'] as $plural=>$kind) {
            $table=$plural==='refund_authorizations'?'accounting_refund_authorizations':'accounting_sales_'.$plural;
            foreach (DB::table($table)->where('enrollment_id',$en->id)->where('status','<>','voided')->lockForUpdate()->get() as $source)
                abort_unless($this->postedSource($kind,$source->id),422,'Resolve existing source documents before issuing supplementary consideration.');
        }
        foreach (DB::table('payments')->whereIn('payment_schedule_id',DB::table('payment_schedules')->where('deal_id',$en->deal_id)->select('id'))->lockForUpdate()->get() as $payment) {
            $clearing=DB::table('accounting_sales_clearings')->where('enrollment_id',$en->id)->where('payment_id',$payment->id)->where('status','confirmed')->lockForUpdate()->first();
            abort_unless($clearing&&$this->postedSource('clearing',$clearing->id),422,'Resolve existing recorded but uncleared receipts before reserving supplementary consideration.');
        }
        $d=$this->deal($en->deal_id,$actor);
        $tax=DB::table('accounting_tax_code_versions')->where('entity_id',$entity)->where('id',$r->tax_version_id)->first();
        abort_unless($tax&&(int)(app(AccountingGovernance::class)->effective('tax',$entity,$r->document_date,$tax->code)?->id??0)===(int)$tax->id
            && \Brick\Math\BigDecimal::of($tax->rate)->isEqualTo($d->tax_percentage??'0'),422,'Use the effective approved tax version matching the original contract VAT rate.');
        $net=CommissionMath::proportion($r->gross_minor,10000,10000+CommissionMath::cents($tax->rate));
        return ['net_minor'=>$net,'vat_minor'=>$r->gross_minor-$net];
    }
}
