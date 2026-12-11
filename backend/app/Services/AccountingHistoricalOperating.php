<?php
namespace App\Services;

use Illuminate\Support\Facades\{DB,Schema,Validator};
use Illuminate\Support\Str;

/** Opening facts share the original GL, supplier masters and asset lifecycle. No historical cash replay. */
class AccountingHistoricalOperating
{
    public function enabled():bool
    {
        return config('accounting.historical_operating_enabled') && config('accounting.operations_enabled')
            && Schema::hasTable('accounting_historical_operating_adoptions');
    }
    public function permission(object $actor,string $action):void
    {
        foreach(['purchases','lifecycle'] as $domain) app(AccountingOperations::class)->permission($actor,$domain,$action);
    }
    public function adoption(int $id):?object
    {
        return Schema::hasTable('accounting_historical_operating_adoptions')
            ? DB::table('accounting_historical_operating_adoptions')->where('operation_id',$id)->first() : null;
    }
    public function posted(object $r):bool
    {
        if(!Schema::hasTable('accounting_historical_operating_adoptions'))return false;
        return DB::table('accounting_historical_operating_adoptions as h')->join('accounting_opening_postings as o','o.id','=','h.opening_id')
            ->join('accounting_outbox as x','x.journal_id','=','o.journal_id')->where('h.operation_id',$r->id)->where('h.entity_id',$r->entity_id)->where('o.status','posted')->exists();
    }
    public function guard(object $r):void
    {
        if(!isset(json_decode($r->input,true)['historical_opening']))return;
        abort_unless($this->enabled(),503,'Historical supplier/asset continuity is disabled.');
        $h=$this->adoption($r->id);
        abort_unless($h&&$this->posted($r)&&hash_equals($h->snapshot_sha256,AccountingSalesPosting::fingerprint(json_decode($h->snapshot,true)))
            &&hash_equals($r->plan_sha256,AccountingSalesPosting::fingerprint(json_decode($r->plan,true))),409,'Historical operating authority is unavailable or changed.');
    }
    public function dependencies(object $r,object $actor):void
    {
        if(!Schema::hasTable('accounting_historical_operating_adoptions'))return;
        $input=json_decode($r->input,true);
        foreach(['invoice_id','advance_id','deposit_id','root_id','purchase_invoice_id']as$key)if(!empty($input[$key])){
            if(!is_scalar($input[$key])||filter_var($input[$key],FILTER_VALIDATE_INT)===false)continue; // The typed planner returns the normal validation error.
            $parent=DB::table('accounting_operations')->where('entity_id',$r->entity_id)->where('id',$input[$key])->first();
            if($parent&&isset(json_decode($parent->input,true)['historical_opening'])){
                $this->guard($parent);$visible=app(AccountingOperations::class)->document($r->entity_id,$parent->id,$actor);
                abort_unless($visible->exhibition_id===$r->exhibition_id,422,'Retain the original historical exhibition scope.');
                abort_unless($r->document_date>=$parent->accounting_date&&$r->accounting_date>=$parent->accounting_date,422,'New historical-source movements must be on or after the reviewed opening boundary; do not replay prior settlements or disposals.');
            }
        }
    }
    public function openingCenter(int $entity,int $opening,int $center):bool
    {
        $o=DB::table('accounting_opening_postings')->where('entity_id',$entity)->where('id',$opening)->first();
        return $o&&collect(json_decode($o->plan,true)['operating']??[])->contains(fn($p)=>$p['domain']==='lifecycle'&&(int)($p['plan']['cost_center_id']??0)===$center);
    }
    public function documentLines(object $r):?array
    {
        if(!$this->adoption($r->id))return null;
        abort_unless($this->posted($r),409,'The historical opening is not posted.');
        return DB::table('accounting_historical_operating_entries')->where('entity_id',$r->entity_id)->where('operation_id',$r->id)->orderBy('journal_line_id')->get()->map(fn($l)=>['account_id'=>$l->account_id,'debit'=>CommissionMath::money($l->debit_minor),'credit'=>CommissionMath::money($l->credit_minor)])->all();
    }
    public function acquisitionCreditBasis(object $invoice,object $root):?object
    {
        if(!isset(json_decode($invoice->input,true)['historical_opening']))return null;
        $this->guard($invoice);$this->guard($root);$p=json_decode($invoice->plan,true);$b=json_decode($root->plan,true);
        abort_unless($root->kind==='asset_register'&&(int)($b['purchase_invoice_id']??0)===(int)$invoice->id&&$this->adoption($root->id),422,'Bind the asset to its exact reviewed original supplier invoice.');
        $cost=$p['lines'][0];$a=DB::table('accounting_accounts')->where('entity_id',$invoice->entity_id)->where('id',$cost['account_id'])->first();abort_unless($a&&$a->posting&&$a->control_ledger===null,422);
        return (object)['account_id'=>(int)$a->id,'cost_center_id'=>$cost['cost_center_id']??null,'debit_minor'=>$this->amount($cost['debit']),'control_ledger'=>null,'historical_authority_sha256'=>$this->adoption($invoice->id)->snapshot_sha256];
    }
    private function amount(string $v):int{return AccountingLedger::minor($v);}
    private function account(int $entity,int $id,string $type,?string $control=null,?string $normal=null):object
    {
        return app(AccountingOperations::class)->account($entity,$id,$type,$control,$normal);
    }
    private function control(array $lines,int $account,int $debit,int $credit,string $role,?int $forced=null):array
    {
        if(!$debit&&!$credit)return [];
        $matches=[];foreach($lines as $i=>$line)if((!$forced||$forced===$i+1)&&(int)$line['account_id']===$account
            &&$this->amount($line['debit'])===$debit&&$this->amount($line['credit'])===$credit)$matches[]=$i+1;
        abort_unless(count($matches)===1,422,'Each supplier/asset component requires one exact, distinct closing row.');
        return [['line_number'=>$matches[0],'account_id'=>$account,'debit_minor'=>$debit,'credit_minor'=>$credit,'role'=>$role]];
    }
    public function plans(int $entity,array $lines,string $boundary,object $actor):array
    {
        $out=[];$keys=[];$claimed=[];
        foreach($lines as $index=>$line){
            if(!isset($line['operating_opening']))continue;
            abort_unless($this->enabled(),503,'Historical supplier/asset cutover is disabled.');$this->permission($actor,'view');
            abort_if(isset($line['customer_opening'],$line['commission_opening'])||isset($line['customer_opening'])||isset($line['commission_opening'])||isset($line['fx_profile_id']),422,'One opening schedule owns a carrier row.');
            $d=$line['operating_opening'];$kind=$d['kind']??'';
            $common=['kind'=>'required|in:invoice,advance,deposit,asset','exhibition_id'=>'required|integer','original_reference'=>'required|string|min:1|max:100','original_date'=>'required|date_format:Y-m-d|before:'.$boundary,'evidence_reference'=>'required|string|min:12|max:1000'];
            $rules=$kind==='asset'?[
                'code'=>'required|string|regex:/^[A-Z0-9_-]{2,30}$/D','cost'=>'required|string','accumulated_depreciation'=>'required|string','residual'=>'required|string','remaining_days'=>'required|integer|min:0|max:36500',
                'available_on'=>'required|date_format:Y-m-d|before:'.$boundary,'asset_account_id'=>'required|integer','depreciation_account_id'=>'required|integer','expense_account_id'=>'required|integer','cost_center_id'=>'nullable|integer','supplier_source_key'=>'nullable|string|max:191','depreciation_source_key'=>'nullable|string|max:191',
            ]:['party_id'=>'required|integer',...($kind==='invoice'?[
                'net'=>'required|string','vat'=>'required|string','credited_gross'=>'required|string','credited_net'=>'required|string','settled_gross'=>'required|string','due_date'=>'nullable|date_format:Y-m-d','recoverable'=>'required|boolean','credit_account_id'=>'required|integer','tax_adjustment_account_id'=>'required|integer',
            ]:['original_amount'=>'required|string','previously_used'=>'required|string',...($kind==='deposit'?['deposit_account_id'=>'required|integer']:[])])];
            abort_if(array_diff(array_keys($d),array_keys($common+$rules)),422,'Unsupported historical operating fields.');$d=Validator::make($d,$common+$rules)->validate();foreach($d as$k=>$value)if($value!==null&&(str_ends_with($k,'_id')||$k==='remaining_days'))$d[$k]=(int)$value;if(isset($d['recoverable']))$d['recoverable']=(bool)$d['recoverable'];
            app(AccountingLedger::class)->exhibition($d['exhibition_id'],$actor);
            abort_unless(app(RecordAccess::class)->query('exhibitions',$actor)->where('id',$d['exhibition_id'])->exists(),404);
            $reference=mb_strtoupper(trim($d['original_reference']));abort_unless($reference===$d['original_reference'],422,'Use the exact trimmed uppercase original reference.');
            $controls=[];$input=['historical_opening'=>true];$plan=['lines'=>[],'items'=>[]];$party=null;$setup=null;
            if($kind==='asset'){
                abort_unless(app(AccountingLifecycle::class)->enabled(),503,'Asset lifecycle is required for historical asset continuity.');
                $cost=$this->amount($d['cost']);$dep=$this->amount($d['accumulated_depreciation']);$residual=$this->amount($d['residual']);
                abort_unless($cost>0&&$dep+$residual<=$cost&&($d['remaining_days']>0||$dep+$residual===$cost)&&$d['available_on']>=$d['original_date'],422,'Reconcile original cost, prior depreciation, residual and remaining useful life.');
                $this->account($entity,$d['asset_account_id'],'asset','asset');$this->account($entity,$d['depreciation_account_id'],'asset','asset','credit');$this->account($entity,$d['expense_account_id'],'expense');
                abort_unless($d['asset_account_id']!==$d['depreciation_account_id'],422);
                if(!empty($d['cost_center_id'])){ $c=DB::table('accounting_cost_centers')->where('entity_id',$entity)->where('id',$d['cost_center_id'])->first();abort_unless($c&&($c->exhibition_id===null||(int)$c->exhibition_id===$d['exhibition_id']),422); }
                $key=hash('sha256',$entity.'|asset|'.$d['code']);
                abort_if(DB::table('accounting_operating_parties')->where('entity_id',$entity)->where('code',$d['code'])->exists()||DB::table('accounting_lifecycle_claims')->where('code_key',hash('sha256',$entity.'|'.$d['code']))->where('status','active')->exists(),409,'Asset identity already belongs to a retained lifecycle.');
                $depRow=null;if(!empty($d['depreciation_source_key'])){$depRow=array_search($d['depreciation_source_key'],array_column($lines,'source_key'),true);abort_unless($depRow!==false,422,'Select the exact accumulated depreciation closing source row.');$depRow++;}$controls=[...$this->control($lines,$d['asset_account_id'],$cost,0,'asset_cost',$index+1),...$this->control($lines,$d['depreciation_account_id'],0,$dep,'asset_depreciation',$depRow)];
                $plan+=['original_line_id'=>null,'purchase_invoice_id'=>null,'code'=>$d['code'],'code_key'=>hash('sha256',$entity.'|'.$d['code']),'cost_minor'=>$cost,'historical_depreciation_minor'=>$dep,'historical_remaining_days'=>$d['remaining_days'],'original_available_on'=>$d['available_on'],
                    'asset_account_id'=>$d['asset_account_id'],'depreciation_account_id'=>$d['depreciation_account_id'],'expense_account_id'=>$d['expense_account_id'],'cost_center_id'=>$d['cost_center_id']??null,'available_on'=>$boundary,'useful_days'=>max(1,$d['remaining_days']),'residual_minor'=>$residual,'method'=>'daily_straight_line'];
                $domain='lifecycle';$sourceKind='asset_register';
            }else{
                $party=DB::table('accounting_operating_parties')->where('entity_id',$entity)->where('id',$d['party_id'])->where('kind','supplier')->lockForUpdate()->first();abort_unless($party,404);
                $setup=app(AccountingOperations::class)->document($entity,$party->setup_id,$actor);
                abort_unless(DB::table('accounting_party_exhibitions')->where('party_id',$party->id)->where('exhibition_id',$d['exhibition_id'])->exists(),404);
                $map=array_map('intval',json_decode($party->profile,true));$this->account($entity,$map['payable_account_id'],'liability','supplier');$this->account($entity,$map['advance_account_id'],'asset','supplier');$this->account($entity,$map['bank_account_id'],'asset');
                $key=hash('sha256',$kind==='invoice'?$entity.'|supplier|'.$party->id.'|invoice|'.$reference:$entity.'|historical-cash|'.$reference);$plan['party_id']=$party->id;
                if($kind==='invoice'){
                    $net=$this->amount($d['net']);$vat=$this->amount($d['vat']);$gross=$net+$vat;$credited=$this->amount($d['credited_gross']);$creditedNet=$this->amount($d['credited_net']);$settled=$this->amount($d['settled_gross']);
                    abort_unless($gross>0&&$credited+$settled<=$gross&&$creditedNet===CommissionMath::proportion($net,$credited,$gross)&&(empty($d['due_date'])||$d['due_date']>=$d['original_date']),422,'Original invoice, credits and prior settlements must reconcile exactly.');
                    foreach(['credit_account_id','tax_adjustment_account_id']as$field){$a=DB::table('accounting_accounts')->where('entity_id',$entity)->where('id',$d[$field])->first();abort_unless($a&&$a->posting&&$a->control_ledger===null&&!in_array((int)$a->id,[(int)$map['bank_account_id'],...app(AccountingLifecycle::class)->cashAccounts($entity)],true),422,'Review distinct noncontrol credit/VAT adjustment mappings, never cash or supplier/asset controls.');}
                    abort_unless($d['credit_account_id']!==$d['tax_adjustment_account_id'],422);
                    abort_if(DB::table('accounting_operations')->where('entity_id',$entity)->where('party_id',$party->id)->whereIn('kind',['invoice','direct_expense'])->where('invoice_identity',$reference)->exists(),409,'Original supplier invoice already represented.');
                    $closing=$gross-$credited-$settled;$controls=$this->control($lines,$map['payable_account_id'],0,$closing,'supplier_payable',$closing?$index+1:null);
                    if(!$closing){$a=DB::table('accounting_accounts')->find($line['account_id']);abort_unless($a&&$a->control_ledger===null,422,'A zero payable schedule attaches to a real noncontrol row.');}
                    $remainingNet=$net-$creditedNet;$remainingVat=$vat-($credited-$creditedNet);
                    $plan['lines']=[['account_id'=>$d['credit_account_id'],'debit'=>CommissionMath::money($remainingNet+($d['recoverable']?0:$remainingVat)),'credit'=>'0.00']];
                    $plan+=['net_minor'=>$net,'vat_minor'=>$vat,'gross_minor'=>$gross,'recoverable'=>$d['recoverable'],'supplier_invoice_number'=>$reference,'historical_credited_minor'=>$credited,'historical_settled_minor'=>$settled,'historical_tax_account_id'=>$d['tax_adjustment_account_id']];
                    $input+=['supplier_invoice_number'=>$reference,'due_date'=>$d['due_date']??null];
                }else{
                    abort_if(DB::table('accounting_operations')->where('entity_id',$entity)->where('execution_identity',$reference)->exists(),409,'Original cash reference is already represented.');$input['execution_reference']=$reference;$original=$this->amount($d['original_amount']);$used=$this->amount($d['previously_used']);abort_unless($original>0&&$used<=$original,422,'Reconcile the actual remaining advance/deposit, excluding represented prior uses.');$closing=$original-$used;
                    $account=$kind==='deposit'?$d['deposit_account_id']:$map['advance_account_id'];$this->account($entity,$account,'asset','supplier');if($kind==='deposit')abort_if($account===$map['advance_account_id'],422,'Deposits and allocatable advances require separate controls.');
                    $controls=$this->control($lines,$account,$closing,0,'supplier_'.$kind,$index+1);if(!$closing){$carrier=DB::table('accounting_accounts')->find($line['account_id']);abort_unless($carrier&&$carrier->control_ledger===null,422,'A zero advance/deposit attaches to a real noncontrol row.');}$plan['gross_minor']=$closing;if($kind==='deposit')$plan['deposit_account_id']=$account;
                }
                $domain='purchases';$sourceKind=$kind;
            }
            abort_if(isset($keys[$key])||DB::table('accounting_historical_operating_adoptions')->where('identity_key',$key)->lockForUpdate()->first(),409,'Historical source identity already represented.');$keys[$key]=true;
            foreach($controls as $c){abort_if(isset($claimed[$c['line_number']]),422,'Two historical schedules cannot own the same closing control row.');$claimed[$c['line_number']]=true;}
            $out[]=['source_key'=>$line['source_key'],'identity_key'=>$key,'domain'=>$domain,'kind'=>$sourceKind,'exhibition_id'=>$d['exhibition_id'],'evidence'=>$d,'party_id'=>$party?->id,'party_sha256'=>$party?AccountingSalesPosting::fingerprint([(array)$party,(array)$setup]):null,'controls'=>$controls,'input'=>$input,'plan'=>$plan,'boundary'=>$boundary];
        }
        foreach($out as $p)if(!empty($p['evidence']['supplier_source_key']))abort_unless(collect($out)->contains(fn($s)=>$s['source_key']===$p['evidence']['supplier_source_key']&&$s['kind']==='invoice'&&$s['exhibition_id']===$p['exhibition_id']&&$s['evidence']['original_reference']===$p['evidence']['original_reference']),422,'Asset supplier link must identify the same original invoice and event in this closing package.');
        foreach($out as$invoice)if($invoice['kind']==='invoice'){$assets=collect($out)->filter(fn($p)=>($p['evidence']['supplier_source_key']??null)===$invoice['source_key'])->sum(fn($p)=>$p['plan']['cost_minor']);$v=$invoice['evidence'];$net=$this->amount($v['net'])-$this->amount($v['credited_net']);$vat=$this->amount($v['vat'])-($this->amount($v['credited_gross'])-$this->amount($v['credited_net']));abort_unless($assets<=$net+($v['recoverable']?0:$vat),422,'Linked asset costs exceed the original remaining invoice cost.');}
        if($out)foreach($lines as$i=>$line){$a=DB::table('accounting_accounts')->where('entity_id',$entity)->where('id',$line['account_id'])->first();if(in_array($a?->control_ledger,['supplier','asset'],true))abort_unless(isset($claimed[$i+1]),422,'Every supplier/asset control row needs exactly one detailed closing owner.');}
        return $out;
    }
    public function record(object $j,object $opening,array $plans,$journalLines,int $reviewer):void
    {
        $ids=[];usort($plans,fn($a,$b)=>($a['domain']==='lifecycle')<=>($b['domain']==='lifecycle'));
        foreach($plans as $p){$plan=$p['plan'];if(!empty($p['evidence']['supplier_source_key']))$plan['purchase_invoice_id']=$ids[$p['evidence']['supplier_source_key']];
            $id=DB::table('accounting_operations')->insertGetId(['entity_id'=>$j->entity_id,'domain'=>$p['domain'],'kind'=>$p['kind'],'party_id'=>$p['party_id'],'exhibition_id'=>$p['exhibition_id'],'period_id'=>$j->period_id,'policy_id'=>$j->policy_id,'document_date'=>$p['evidence']['original_date'],'accounting_date'=>$p['boundary'],
                'reference'=>'HIST-'.$opening->id.'-'.(count($ids)+1),'reason'=>'Reviewed historical opening; original '.$p['evidence']['original_reference'],'evidence_reference'=>$p['evidence']['evidence_reference'],'input'=>json_encode($p['input']),'plan'=>json_encode($plan),'plan_sha256'=>AccountingSalesPosting::fingerprint($plan),'command_key'=>(string)Str::uuid(),'request_sha256'=>AccountingSalesPosting::fingerprint($p),'created_by'=>$opening->created_by,'created_at'=>now()]);
            DB::table('accounting_operations')->where('id',$id)->update(['status'=>'approved','approved_by'=>$reviewer,'approved_at'=>now(),'review_note'=>'Original independently reviewed closing package #'.$opening->review_id]);
            $source=DB::table('accounting_operations')->find($id);if($p['domain']==='lifecycle'){app(AccountingLifecycle::class)->approved($source,\App\Models\User::findOrFail($reviewer));$source=DB::table('accounting_operations')->find($id);}
            DB::table('accounting_historical_operating_adoptions')->insert(['entity_id'=>$j->entity_id,'operation_id'=>$id,'opening_id'=>$opening->id,'identity_key'=>$p['identity_key'],'snapshot'=>json_encode($p),'snapshot_sha256'=>AccountingSalesPosting::fingerprint($p),'created_at'=>now()]);
            foreach($p['controls'] as $control){$line=$journalLines[$control['line_number']-1];DB::table('accounting_historical_operating_entries')->insert(['entity_id'=>$j->entity_id,'operation_id'=>$id,'party_id'=>$source->party_id,'journal_id'=>$j->id,'journal_line_id'=>$line->id,'account_id'=>$line->account_id,'debit_minor'=>$line->debit_minor,'credit_minor'=>$line->credit_minor,'role'=>$control['role'],'created_at'=>now()]);}
            $ids[$p['source_key']]=$id;
        }
    }
    public function queryPosted($q,string $alias='s')
    {
        return $q->where(function($q)use($alias){$q->whereIn($alias.'.journal_id',DB::table('accounting_outbox')->select('journal_id'));if(Schema::hasTable('accounting_historical_operating_adoptions'))$q->orWhereIn($alias.'.id',DB::table('accounting_historical_operating_adoptions as h')->join('accounting_opening_postings as o','o.id','=','h.opening_id')->join('accounting_outbox as x','x.journal_id','=','o.journal_id')->where('o.status','posted')->select('h.operation_id'));});
    }
}
