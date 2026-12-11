<?php
namespace App\Services;

use Illuminate\Support\Facades\{DB,Schema};

/** Reconcile existing approvals and versions; never synthesize original prices or earned lots. */
class AccountingOpeningAmendments
{
    public const KINDS=['discount','commission_rate'];
    public function available():bool
    {
        return (bool)config('accounting.historical_amendments_enabled')
            &&app(AccountingOpeningAdjustments::class)->available()
            &&Schema::hasTable('accounting_opening_amendment_audits');
    }
    public function writable(int $en):bool
    {
        if(!Schema::hasTable('accounting_customer_opening_adjustments'))return true;
        $owned=DB::table('accounting_customer_opening_adjustments')->where('enrollment_id',$en)->whereIn('native_kind',self::KINDS)
            ->when(DB::transactionLevel()>0,fn($q)=>$q->sharedLock())->first(['id']);
        return !$owned||$this->available();
    }
    private function canonical(array|object $row):array
    {
        $r=(array)$row;$out=[];
        foreach(['amount','base_price','discount_percentage','tax_percentage','commission_percentage']as$k){
            abort_if(isset($r[$k])&&(!preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D',(string)$r[$k])||(str_ends_with($k,'percentage')&&CommissionMath::cents($r[$k])>10000)),422,'Malformed original financial audit values.');
            $out[$k]=isset($r[$k])?CommissionMath::cents($r[$k]):null;
        }
        foreach(['client_id','exhibition_id','salesperson_id','booth_id','sponsorship_package_id']as$k)$out[$k]=isset($r[$k])?(int)$r[$k]:null;
        foreach(['currency','type']as$k)$out[$k]=$r[$k]??null;
        return $out;
    }
    public function suggestions(object $w):array
    {
        $approval=DB::table('audit_logs')->where('resource','workflow_requests')->where('record_id',$w->id)->where('action','approved')->orderByDesc('id')->first();
        $change=$approval?DB::table('audit_logs')->where('resource','deals')->where('record_id',$w->deal_id)->where('action','update')->where('id','<',$approval->id)->orderByDesc('id')->first():null;
        return ['amendment_audit_id'=>$change?->id,'approval_audit_id'=>$approval?->id];
    }
    public function proof(object $w,array $input,object $deal,string $invoiceDate,object $actor,string $boundary):array
    {
        abort_unless($this->available(),503,'Historical pricing/rate amendment adoption is disabled.');
        if($w->kind==='commission_rate')app(AccountingHistoricalCommissions::class)->permission($actor);
        $suggested=$this->suggestions($w);
        abort_unless(isset($input['amendment_audit_id'],$input['approval_audit_id'])
            &&(int)$input['amendment_audit_id']===(int)$suggested['amendment_audit_id']
            &&(int)$input['approval_audit_id']===(int)$suggested['approval_audit_id'],422,'Select the exact original contract and approval audit records.');
        $audit=DB::table('audit_logs')->where('id',$input['amendment_audit_id'])->lockForUpdate()->first();
        $approval=DB::table('audit_logs')->where('id',$input['approval_audit_id'])->lockForUpdate()->first();
        abort_unless($audit&&$approval&&(int)$audit->user_id===(int)$w->reviewed_by&&(int)$approval->user_id===(int)$w->reviewed_by
            &&$audit->created_at>=$w->created_at&&$audit->created_at<=$w->reviewed_at&&$approval->created_at>=$w->reviewed_at
            &&substr($approval->created_at,0,10)<$boundary,422,'Original amendment audits must match the independent review actor and pre-cutover chronological interval.');
        $approved=json_decode($approval->after,true);$pending=json_decode($approval->before,true);$approvedPayload=json_decode($approved['payload']??'null',true);$workflowPayload=json_decode($w->payload,true);
        abort_unless(is_array($approvedPayload)&&is_array($workflowPayload),422,'Retain the exact original approved payload.');
        abort_unless(($pending['status']??null)==='pending'&&($approved['status']??null)==='approved'
            &&(int)($approved['id']??0)===(int)$w->id&&(int)($approved['deal_id']??0)===(int)$deal->id
            &&($approved['kind']??null)===$w->kind&&(int)($approved['requested_by']??0)===(int)$w->requested_by
            &&(int)($approved['reviewed_by']??0)===(int)$w->reviewed_by
            &&($approved['reviewed_at']??null)===$w->reviewed_at&&($approved['review_note']??null)===$w->review_note
            &&AccountingSalesPosting::fingerprint($approvedPayload)===AccountingSalesPosting::fingerprint($workflowPayload),422,'Original approval audit does not match this request.');
        abort_unless($input['occurred_on']===substr($w->reviewed_at,0,10),422,'Use the original effective approval date for pricing/rate amendments.');
        if($w->kind==='discount')abort_unless($input['occurred_on']<$invoiceDate,422,'Post-invoice pricing needs original fiscal correction/version evidence; do not reprice an issued invoice.');
        $before=json_decode($audit->before,true);$after=json_decode($audit->after,true);abort_unless(is_array($before)&&is_array($after),422);
        $old=$this->canonical($before);$new=$this->canonical($after);$expected=$before;$payload=json_decode($w->payload,true);
        $field=$w->kind==='discount'?'discount_percentage':'commission_percentage';
        abort_unless(array_keys($payload)===[$field],422,'Use a single original pricing or rate amendment.');$expected[$field]=$payload[$field];
        if($w->kind==='discount'){
            abort_unless(isset($before['base_price']),422);$base=CommissionMath::cents($before['base_price']);$net=$base-CommissionMath::proportion($base,CommissionMath::cents($payload[$field]),10000);
            $expected['amount']=CommissionMath::money($net+CommissionMath::proportion($net,CommissionMath::cents($before['tax_percentage']??0),10000));
        }
        abort_unless($new===$this->canonical($expected)&&$old!==$new,422,'Original approved delta must explain the exact contract change without identity, tax or attribution changes.');
        try{CommissionMath::terms((object)$before);CommissionMath::terms((object)$after);}catch(\InvalidArgumentException $e){abort(422,'Original negotiated prices and tax do not reconcile.');}
        $visible=['amount','base_price','discount_percentage','tax_percentage'];if($w->kind==='commission_rate')$visible[]='commission_percentage';
        return ['audit'=>['id'=>(int)$audit->id,'sha256'=>AccountingSalesPosting::fingerprint((array)$audit)],
            'approval'=>['id'=>(int)$approval->id,'sha256'=>AccountingSalesPosting::fingerprint((array)$approval)],
            'before'=>array_intersect_key($before,array_flip($visible)),'after'=>array_intersect_key($after,array_flip($visible)),
            'contract_before'=>$old,'contract_after'=>$new];
    }
    public function reconcile(array $history,object $deal,object $actor):void
    {
        $amendments=array_values(array_filter($history,fn($h)=>isset($h['amendment'])));if(!$amendments)return;
        usort($amendments,fn($a,$b)=>$a['amendment']['audit']['id']<=>$b['amendment']['audit']['id']);
        $first=$amendments[0]['amendment']['audit']['id'];$last=$amendments[0]['amendment']['contract_before'];$ids=array_column(array_column($amendments,'amendment'),'audit');$ids=array_column($ids,'id');$seen=[];
        foreach(DB::table('audit_logs')->where('resource','deals')->where('record_id',$deal->id)->where('id','>=',$first)->orderBy('id')->lockForUpdate()->get()as$r){
            $before=json_decode($r->before??'null',true);$after=json_decode($r->after??'null',true);abort_unless(is_array($before)&&is_array($after),422,'Retain the complete contract audit chain.');
            $b=$this->canonical($before);$a=$this->canonical($after);if($a===$b)continue;
            abort_unless(in_array((int)$r->id,$ids,true)&&$b===$last,422,'Unexplained or discontinuous original pricing/rate history.');$last=$a;$seen[]=(int)$r->id;
        }
        abort_unless($seen===$ids&&$last===$this->canonical($deal),422,'Original amendments must reach the exact current contract.');
        $account=DB::table('commission_accounts')->where('deal_id',$deal->id)->lockForUpdate()->first();
        if(!$account){abort_if(collect($history)->contains(fn($h)=>$h['workflow']['kind']==='commission_rate'),422,'Rate history requires its original reconciled employee account.');return;}
        app(AccountingHistoricalCommissions::class)->permission($actor);
        $baseline=DB::table('commission_actions')->where('account_id',$account->id)->where('kind','historical_baseline')->where('status','approved')->lockForUpdate()->first();$baselineIds=$baseline?json_decode($baseline->payload,true)['opening_adjustment_ids']??[]:[];
        foreach($amendments as$h){$w=$h['workflow'];if(in_array((int)$w['id'],array_map('intval',$baselineIds),true))continue;
            $versions=DB::table('commission_policy_versions')->where('account_id',$account->id)->where('workflow_request_id',$w['id'])->lockForUpdate()->get();
            abort_unless($versions->count()===1,422,'Retain the original native commission version or explicit baseline membership for each amendment.');$v=$versions->first();
            $expected=$h['amendment']['contract_after'];$net=$expected['base_price']===null?CommissionMath::proportion($expected['amount'],10000,10000+$expected['tax_percentage']):$expected['base_price']-CommissionMath::proportion($expected['base_price'],$expected['discount_percentage'],10000);
            abort_unless(CommissionMath::cents($v->gross_contract)===$expected['amount']&&CommissionMath::cents($v->rate)===$expected['commission_percentage']&&CommissionMath::cents($v->commissionable_basis)===$net&&CommissionMath::cents($v->vat)===$expected['amount']-$net&&$v->basis_rule==='net_after_discount_excluding_vat',422,'The native amendment policy must match its original negotiated price, VAT and rate.');
            abort_unless(DB::table('commission_ledger_entries')->where('account_id',$account->id)->where('version_id',$v->id)->where('workflow_request_id',$w['id'])->where('kind','terms')->lockForUpdate()->first(),422,'The original policy version needs its native immutable terms effect.');
        }
        $version=app(CommissionLedger::class)->version($account);
        abort_unless(CommissionMath::cents($version->gross_contract)===CommissionMath::cents($deal->amount)&&CommissionMath::cents($version->rate)===CommissionMath::cents($deal->commission_percentage),422,'The retained prospective policy must match the current approved contract and rate.');
    }
    public function record(int $adjustment,array $proof):void
    {
        foreach(['audit','approval']as$kind)DB::table('accounting_opening_amendment_audits')->insert(['adjustment_id'=>$adjustment,'audit_log_id'=>$proof[$kind]['id'],'audit_sha256'=>$proof[$kind]['sha256'],'created_at'=>now()]);
    }
}
