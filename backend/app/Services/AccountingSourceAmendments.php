<?php
namespace App\Services;
use App\Models\User;
use Illuminate\Support\Facades\{DB,Schema,Validator};
use Illuminate\Support\Str;

/** Two-person cancellation/replacement of unposted sources, never a posted GL reversal. */
class AccountingSourceAmendments extends AccountingSalesPosting
{
    public const TABLES = ['debit_notes'=>'accounting_sales_debit_notes', 'chargebacks'=>'accounting_sales_chargebacks', 'invoices'=>'accounting_sales_invoices','clearings'=>'accounting_sales_clearings','allocations'=>'accounting_sales_allocations',
        'credit_notes'=>'accounting_sales_credit_notes','refund_authorizations'=>'accounting_refund_authorizations','refunds'=>'accounting_sales_refunds','commission_posts'=>'accounting_commission_posts'];
    private const FIELDS = ['debit_notes'=>['debit_reference','invoice_id','tax_version_id','amount','evidence_reference'], 'chargebacks'=>['clearing_id','amount','fee_amount','fee_account_id','reversed_on','reversal_reference','evidence_reference'], 'invoices'=>['crm_invoice_id','tax_version_id'],'clearings'=>['payment_id','cleared_on','clearing_reference','evidence_reference'],
        'allocations'=>['invoice_id','clearing_id','amount'],'credit_notes'=>['invoice_id','amount'],'refund_authorizations'=>['clearing_id','amount','refund_account_id'],
        'refunds'=>['authorization_id','amount','executed_on','execution_reference','evidence_reference'],'commission_posts'=>['effect_id']];
    public function available(): bool { return config('accounting.source_amendments_enabled') && app(AccountingSalesAdjustments::class)->adjustmentsEnabled() && Schema::hasTable('accounting_source_amendments'); }
    private function source(int $entity,string $kind,int $id,object $actor): array
    {
        abort_unless(isset(self::TABLES[$kind]),422);
        $candidate=DB::table(self::TABLES[$kind])->where('entity_id',$entity)->where('id',$id)->first(); abort_unless($candidate,404);
        $en=$this->enrollment($entity,$candidate->enrollment_id,$actor);
        if($kind==='commission_posts'){app(CommissionAccess::class)->permission('view',$actor);abort_unless(app(CommissionAccess::class)->commissions($actor)->where('deal_id',$en->deal_id)->exists(),404);}
        $r=$this->scoped(DB::table(self::TABLES[$kind])->where('entity_id',$entity),$actor)->where('id',$id)->lockForUpdate()->first();abort_unless($r,404);
        return [$r,$en];
    }
    private function journal(int $entity,string $kind,int $source): ?object
    {
        $eventKind=['debit_notes'=>'debit_note','chargebacks'=>'chargeback','invoices'=>'invoice','clearings'=>'clearing','allocations'=>'allocation','credit_notes'=>'credit_note','refund_authorizations'=>'refund_authorization','refunds'=>'refund','commission_posts'=>'commission_post'][$kind];
        $event=DB::table('accounting_sales_events')->where('entity_id',$entity)->where('kind',$eventKind)->where('source_id',$source)->first();
        $journal=$event?->journal_id??app(AccountingCustomerOpening::class)->journal($eventKind,$source);return $journal?DB::table('accounting_journals')->where('id',$journal)->lockForUpdate()->first():null;
    }
    private function snapshot(object $r): array { return array_filter((array)$r,fn($key)=>!in_array($key,['active_clearing_reference','active_execution_reference','active_reference'],true),ARRAY_FILTER_USE_KEY); }
    private function journalSnapshot(object $j): array { return ['header'=>(array)$j,'lines'=>DB::table('accounting_journal_lines')->where('journal_id',$j->id)->orderBy('line_number')->lockForUpdate()->get()->map(fn($r)=>(array)$r)->all()]; }
    public function request(int $entity,string $kind,int $source,array $input,object $actor): int
    {
        app(AccountingLedger::class)->entity($entity,$actor,'prepare');app(PermissionPolicy::class)->authorize('accounting.sales_prepare',$actor);
        abort_unless(isset(self::TABLES[$kind]),422);
        abort_unless($this->available(),503,'Source amendment writes are disabled.');
        abort_if(array_diff(array_keys($input),['command_key','reason','replacement']),422);
        $v=Validator::make($input,['command_key'=>'required|uuid','reason'=>'required|string|min:12|max:2000','replacement'=>'nullable|array'])->validate();
        $hash=$this->digest(['actor'=>$actor->id,'kind'=>$kind,'source'=>$source,'request'=>$v]);
        return DB::transaction(function()use($entity,$kind,$source,$v,$hash,$actor){
            $this->lock($entity,$actor,'prepare');
            $old=DB::table('accounting_source_amendments')->where('entity_id',$entity)->where('command_key',$v['command_key'])->lockForUpdate()->first();
            if($old){abort_unless(hash_equals($old->request_sha256,$hash),409);return $old->id;}
            // Entity mutex precedes journal/deal locks, matching centralized posting.
            $j=$this->journal($entity,$kind,$source);[$r,$en]=$this->source($entity,$kind,$source,$actor);
            abort_unless($r->status!=='voided' && (!$j||in_array($j->status,['draft','submitted','approved'],true)),422,'Only unposted sources may be amended; use linked financial corrections for posted sources.');
            $replacement=null;
            if(isset($v['replacement'])){
                $fields=[...self::FIELDS[$kind],'period_id','policy_id','document_date','accounting_date'];
                abort_if(array_diff(array_keys($v['replacement']),$fields),422,'Replacement may change only supported source inputs.');
                $replacement=array_intersect_key((array)$r,array_flip($fields));
                if(in_array('amount',self::FIELDS[$kind],true)){$replacement['amount']=CommissionMath::money($r->gross_minor);}
                if($kind==='chargebacks'){$replacement['fee_amount']=CommissionMath::money($r->fee_minor);}
                $replacement=[...$replacement,...$v['replacement'],'command_key'=>(string)Str::uuid(),'enrollment_id'=>$en->id,'reason'=>$v['reason']];
            }
            return DB::table('accounting_source_amendments')->insertGetId(['entity_id'=>$entity,'enrollment_id'=>$en->id,'source_kind'=>$kind,'source_id'=>$source,
                'journal_id'=>$j?->id,'source_sha256'=>$this->digest($this->snapshot($r)),'journal_sha256'=>$j?$this->digest($this->journalSnapshot($j)):null,
                'original_snapshot'=>json_encode($this->snapshot($r),JSON_THROW_ON_ERROR),'replacement_input'=>$replacement?json_encode($replacement,JSON_THROW_ON_ERROR):null,
                'command_key'=>$v['command_key'],'request_sha256'=>$hash,'reason'=>$v['reason'],'created_by'=>$actor->id,'created_at'=>now()]);
        });
    }
    public function approveAmendment(int $entity,int $id,object $actor): ?int
    {
        abort_unless($this->available(),503,'Source amendment writes are disabled.');
        return DB::transaction(function()use($entity,$id,$actor){
            $this->lock($entity,$actor,'sales_approve');
            $a=$this->scoped(DB::table('accounting_source_amendments')->where('entity_id',$entity),$actor)->where('id',$id)->lockForUpdate()->first();abort_unless($a,404);
            abort_if((int)$a->created_by===(int)$actor->id,422,'Independent source correction review is required.');
            $j=$this->journal($entity,$a->source_kind,$a->source_id);[$r]=$this->source($entity,$a->source_kind,$a->source_id,$actor);
            if($a->status==='approved'){return $a->replacement_source_id;}
            abort_unless($a->status==='draft' && hash_equals($a->source_sha256,$this->digest($this->snapshot($r)))
                && (($j===null&&$a->journal_id===null)||($j&&hash_equals($a->journal_sha256,$this->digest($this->journalSnapshot($j))))),409,'Source or journal review state changed; prepare a new amendment.');
            abort_unless(!$j||in_array($j->status,['draft','submitted','approved'],true),422,'A posted source cannot be voided.');
            abort_if((int)$r->created_by===(int)$actor->id,422,'The original preparer cannot approve its correction.');
            DB::table('accounting_source_amendments')->where('id',$id)->update(['status'=>'processing','approved_by'=>$actor->id]);
            if($j){DB::table('accounting_journals')->where('id',$j->id)->update(['status'=>'voided','updated_at'=>now()]);}
            DB::table(self::TABLES[$a->source_kind])->where('id',$r->id)->update(['status'=>'voided']);
            $replacement=null;
            if($a->replacement_input){$replacement=app(AccountingSalesPosting::class)->prepare($entity,$a->source_kind,json_decode($a->replacement_input,true,flags:JSON_THROW_ON_ERROR),User::findOrFail($a->created_by));}
            DB::table('accounting_source_amendments')->where('id',$id)->update(['status'=>'approved','approved_at'=>now(),'replacement_source_id'=>$replacement]);
            app(AccountingPostInvoicePrices::class)->sourceVoided($a->source_kind,$r->id);$this->audit($entity,$actor,'sales.source_voided',$r->id,['kind'=>$a->source_kind,'amendment'=>$id,'replacement'=>$replacement,'posted_effect'=>false]);return $replacement;
        });
    }
    public function overview(int $entity,int $deal,object $actor): array
    {
        app(AccountingLedger::class)->entity($entity,$actor);$this->deal($deal,$actor);
        $en=$this->scoped(DB::table('accounting_sales_enrollments')->where('entity_id',$entity)->where('deal_id',$deal),$actor)->pluck('id');
        $compensation=app(PermissionPolicy::class)->allows('commissions.view',$actor) && app(CommissionAccess::class)->commissions($actor)->where('deal_id',$deal)->exists();
        return ['source_amendments_enabled'=>$this->available(),'amendments'=>Schema::hasTable('accounting_source_amendments')?$this->scoped(DB::table('accounting_source_amendments')->where('entity_id',$entity)->whereIn('enrollment_id',$en),$actor)->when(!$compensation,fn($q)=>$q->where('source_kind','<>','commission_posts'))->orderByDesc('id')->get():[]];
    }
}
