<?php
namespace App\Services;
use Illuminate\Support\Facades\{DB,Schema};
class AccountingChargebacks extends AccountingSalesPosting {
    public function available(): bool { return config('accounting.chargebacks_enabled') && app(AccountingSalesAdjustments::class)->adjustmentsEnabled() && Schema::hasTable('accounting_sales_chargebacks'); }
    public function total(int $enrollment,bool $posted=false,?int $clearing=null): int {
        if(!Schema::hasTable('accounting_sales_chargebacks'))return 0;
        $q=DB::table('accounting_sales_chargebacks')->where('enrollment_id',$enrollment)->where('status','confirmed')->when($clearing,fn($q)=>$q->where('clearing_id',$clearing));
        $rows=$q->when(DB::transactionLevel()>0,fn($q)=>$q->lockForUpdate())->get();
        return (int)$rows->filter(fn($r)=>!$posted||$this->posted($r->journal_id))->sum('gross_minor');
    }
    private function posted(?int $journal): bool {return $journal && DB::table('accounting_outbox')->where('journal_id',$journal)->when(DB::transactionLevel()>0,fn($q)=>$q->lockForUpdate())->exists();}
    public function released(string $field,int $id,bool $posted=true): int {
        abort_unless(in_array($field,['clearing_id','invoice_id','allocation_id'],true),500);
        if(!Schema::hasTable('accounting_chargeback_releases'))return 0;
        $rows=DB::table('accounting_chargeback_releases as r')->join('accounting_sales_chargebacks as c','c.id','=','r.chargeback_id')->where('r.'.$field,$id)->where('c.status','confirmed')
            ->when(DB::transactionLevel()>0,fn($q)=>$q->lockForUpdate())->get(['r.gross_minor','c.journal_id']);
        return (int)$rows->filter(fn($r)=>!$posted||$this->posted($r->journal_id))->sum('gross_minor');
    }
    public function plan(int $entity,object $en,object $r,object $actor): array {
        abort_unless($this->available(),503,'Chargebacks are disabled.');$cash=$this->row('clearings',$entity,$r->clearing_id,$actor);
        abort_unless((int)$cash->enrollment_id===(int)$en->id&&$this->postedSource('clearing',$cash->id),422,'Choose an original posted clearing in this enrollment.');
        abort_unless($r->gross_minor>0 && $r->reversed_on<=now('Africa/Cairo')->toDateString() && $r->reversed_on>=$cash->cleared_on && $r->accounting_date>=max($r->reversed_on,$cash->accounting_date),422,'A chargeback must identify an actual nonfuture provider reversal.');
        $adjust=app(AccountingSalesAdjustments::class);$reserved=$adjust->reservedRefunds($cash->id);
        abort_unless($r->gross_minor+$reserved<=$cash->gross_minor,422,'Reversal overlaps an existing refund reservation or original returned funds.');
        $alloc=DB::table('accounting_sales_allocations')->where('clearing_id',$cash->id)->where('status','approved')->orderByDesc('id')->lockForUpdate()->get();
        foreach($alloc as$a)abort_unless($this->postedSource('allocation',$a->id),422,'Resolve pending allocations before preparing a chargeback.');
        $advance=min($r->gross_minor,max(0,$cash->gross_minor-(int)$alloc->sum('gross_minor')+$adjust->releasedAdvance($cash->id)+$this->released('clearing_id',$cash->id)-$reserved));
        $left=$r->gross_minor-$advance;$releases=[];
        foreach($alloc as$a){$credit=(int)DB::table('accounting_credit_releases as r')->join('accounting_sales_credit_notes as c','c.id','=','r.credit_note_id')->where('r.allocation_id',$a->id)->where('c.status','issued')->lockForUpdate()->get(['r.gross_minor'])->sum('gross_minor');
            $part=min($left,max(0,$a->gross_minor-$credit-$this->released('allocation_id',$a->id,false)));if($part){$releases[]=['allocation_id'=>(int)$a->id,'invoice_id'=>(int)$a->invoice_id,'clearing_id'=>(int)$cash->id,'gross_minor'=>$part];$left-=$part;}}
        abort_unless($left===0,422,'Reversal cannot be traced to original funds and allocations.');
        if($r->fee_minor>0){$fee=DB::table('accounting_accounts')->where('entity_id',$entity)->where('id',$r->fee_account_id)->lockForUpdate()->first();abort_unless($fee&&$fee->posting&&$fee->type==='expense'&&$fee->normal_balance==='debit'&&$fee->control_ledger===null,422,'Choose a reviewed provider fee expense account.');}
        return ['to_ar_minor'=>$r->gross_minor-$advance,'to_advance_minor'=>$advance,'release_snapshot'=>json_encode($releases,JSON_THROW_ON_ERROR)];
    }
}
