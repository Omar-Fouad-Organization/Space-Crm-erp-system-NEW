<?php
namespace App\Services;

use Illuminate\Support\Facades\{DB,Validator};

/** Supplier documents, matching and settlements; all amounts use integer minor units. */
class AccountingPurchases
{
    public const KINDS=['supplier','supplier_scope','request','quotation','order','acceptance','invoice','advance','payment','allocation','credit','refund','direct_expense','deposit','deposit_refund','deposit_retention','order_cancel','discrepancy','void'];
    private function o():AccountingOperations{return app(AccountingOperations::class);}
    private function money(string $v):int{$n=AccountingLedger::minor($v);abort_unless($n>0,422,'Use a positive amount.');return $n;}
    private function quantity(string $v):int{abort_unless(preg_match('/^[0-9]+(?:\.[0-9]{1,3})?$/D',$v),422);$n=\Brick\Math\BigDecimal::of($v);abort_unless($n->isGreaterThan(0)&&$n->isLessThanOrEqualTo('1000000000'),422);return $n->multipliedBy(1000)->toScale(0)->toInt();}
    private function validate(array $data,array $rules):array{abort_if(array_diff(array_keys($data),array_keys($rules)),422,'Unsupported document fields.');return Validator::make($data,$rules)->validate();}
    private function parent(int $entity,int $id,string|array $kind,array $v,object $actor):object
    {
        $p=$this->o()->document($entity,$id,$actor);abort_unless($p->domain==='purchases'&&in_array($p->kind,(array)$kind,true)&&$p->exhibition_id===$v['exhibition_id']&&$p->document_date<=$v['document_date'],422,'Use a matching approved source and chronological date.');return $p;
    }
    private function party(int $entity,int $id,?int $expo,object $actor):object
    {
        $p=DB::table('accounting_operating_parties')->where('entity_id',$entity)->where('id',$id)->lockForUpdate()->first();abort_unless($p&&$p->kind==='supplier',404);
        abort_unless(DB::table('accounting_party_exhibitions')->where('party_id',$id)->where('exhibition_id',$expo)->exists(),404);
        $profile=json_decode($p->profile,true);foreach(['payable'=>['liability','supplier'],'advance'=>['asset','supplier'],'bank'=>['asset',null],'input_vat'=>['asset',null]]as$k=>[$type,$control])$this->o()->account($entity,$profile[$k.'_account_id'],$type,$control);
        $p->mapping=$profile;return $p;
    }
    private function budget(object $parent):array{$p=json_decode($parent->plan,true);$keys=['budget_key','budget_code','budget_id','budget_line_code','budget_month','budget_line_amount_minor'];$b=array_intersect_key($p,array_flip($keys));if($b)abort_unless(app(AccountingBudgets::class)->enabled(),503,'Linked budget continuity is disabled.');return $b;}
    private function children(int $entity,string $kind,string $field,int $parent,?int $own=null):array
    {
        $out=[];foreach($this->o()->records($entity,$kind)as$r){if((int)$r->id===$own)continue;$d=json_decode($r->input,true);if((int)($d[$field]??0)===$parent)$out[]=$r;}return $out;
    }
    private function total(int $entity,array $kinds,string $field,int $id,?int $own=null,bool $posted=false):int
    {
        $n=0;foreach($kinds as$kind)foreach($this->children($entity,$kind,$field,$id,$own)as$r)if(!$posted||$this->o()->posted($r))$n+=(int)(json_decode($r->plan,true)['gross_minor']??0);return $n;
    }
    private function itemUsage(int $entity,array $kinds,string $field,int $id,?int $own=null):array
    {
        $used=[];foreach($kinds as$kind)foreach($this->children($entity,$kind,$field,$id,$own)as$r)foreach(json_decode($r->plan,true)['items']??[]as$i)$used[$i['key']]=($used[$i['key']]??0)+$i['quantity_milli'];return $used;
    }
    public function plan(int $entity,string $kind,array $v,object $actor,?int $own=null):array
    {
        abort_unless(in_array($kind,self::KINDS,true),422);$d=$v['data'];$plan=['lines'=>[],'items'=>[]];$lines=[];
        $add=function(int $account,int $debit,int $credit,?int $center=null)use(&$lines){if($debit||$credit)$lines[]=['account_id'=>$account,'debit'=>CommissionMath::money($debit),'credit'=>CommissionMath::money($credit),...($center?['cost_center_id'=>$center]:[])];};
        if($kind==='supplier'){
            $d=$this->validate($d,['code'=>'required|string|regex:/^[A-Z0-9_-]{2,30}$/D','name'=>'required|string|max:200','registration'=>'required|string|min:3|max:191','payable_account_id'=>'required|integer','advance_account_id'=>'required|integer','bank_account_id'=>'required|integer','input_vat_account_id'=>'required|integer']);
            abort_if(DB::table('accounting_operating_parties')->where('entity_id',$entity)->where(fn($q)=>$q->where('code',$d['code'])->orWhere('registration',mb_strtoupper(trim($d['registration']))))->exists(),409,'Supplier identity already exists.');
            foreach(['payable'=>['liability','supplier'],'advance'=>['asset','supplier'],'bank'=>['asset',null],'input_vat'=>['asset',null]]as$k=>[$type,$control])$this->o()->account($entity,$d[$k.'_account_id'],$type,$control);
            abort_unless(count(array_unique(array_intersect_key($d,array_flip(['payable_account_id','advance_account_id','bank_account_id','input_vat_account_id']))))===4,422,'Supplier controls, input VAT and bank must be distinct.');
            $plan['supplier']=$d;return $plan;
        }
        if($kind==='supplier_scope'){
            $d=$this->validate($d,['party_id'=>'required|integer']);$p=DB::table('accounting_operating_parties')->where('entity_id',$entity)->where('kind','supplier')->where('id',$d['party_id'])->first();abort_unless($p,404);$this->o()->document($entity,$p->setup_id,$actor);
            abort_if(DB::table('accounting_party_exhibitions')->where('party_id',$p->id)->where('exhibition_id',$v['exhibition_id'])->exists(),409,'The supplier already belongs to this exhibition scope.');return $plan+['party_id'=>$p->id];
        }
        if($kind==='request'){$d=$this->validate($d,['estimate'=>'required|string','description'=>'required|string|min:8|max:1000','budget_reference'=>'required|string|min:3|max:191','budget_id'=>'nullable|integer','budget_line_code'=>'nullable|string|max:30']);$plan['net_minor']=$this->money($d['estimate']);$plan['budget_reference']=$d['budget_reference'];$plan+=app(AccountingBudgets::class)->purchaseLink($entity,$v['exhibition_id'],$d,$actor)??[];return $plan;}
        if($kind==='void'){
            $d=$this->validate($d,['source_id'=>'required|integer']);$p=$this->o()->document($entity,$d['source_id'],$actor,false);abort_unless($p->exhibition_id===$v['exhibition_id']&&$p->domain==='purchases'&&in_array($p->status,['draft','approved'],true)&&!$this->o()->posted($p)&&!in_array($p->kind,['supplier','supplier_scope','void'],true),422,'Only unposted unconsumed documents can be independently voided.');
            foreach(self::KINDS as$k)foreach($this->o()->records($entity,$k)as$r){if((int)$r->id===$own)continue;$input=json_decode($r->input,true);foreach(['request_id','quotation_id','order_id','acceptance_id','invoice_id','advance_id','deposit_id','discrepancy_id']as$field)abort_if((int)($input[$field]??0)===(int)$p->id,422,'An approved dependent document already consumes this source.');}
            $plan['journal_snapshot']=$p->journal_id?['header'=>(array)DB::table('accounting_journals')->where('id',$p->journal_id)->lockForUpdate()->first(),'lines'=>DB::table('accounting_journal_lines')->where('journal_id',$p->journal_id)->orderBy('line_number')->lockForUpdate()->get()->all()]:null;$plan['source_id']=$p->id;$plan['source_sha256']=AccountingSalesPosting::fingerprint((array)$p);$plan['party_id']=$p->party_id;return $plan;
        }
        if($kind==='quotation'){
            $d=$this->validate($d,['request_id'=>'required|integer','party_id'=>'required|integer','net'=>'required|string']);$request=$this->parent($entity,$d['request_id'],'request',$v,$actor);$plan+=$this->budget($request);$p=$this->party($entity,$d['party_id'],$v['exhibition_id'],$actor);return $plan+['party_id'=>$p->id,'net_minor'=>$this->money($d['net'])];
        }
        if($kind==='order'){
            $d=$this->validate($d,['quotation_id'=>'required|integer','items'=>'required|array|min:1|max:50']);$q=$this->parent($entity,$d['quotation_id'],'quotation',$v,$actor);$plan+=$this->budget($q);$p=$this->party($entity,$q->party_id,$v['exhibition_id'],$actor);$total=0;$keys=[];
            foreach($d['items']as$i){$i=$this->validate($i,['key'=>'required|string|regex:/^[A-Z0-9_-]{1,30}$/D','description'=>'required|string|min:3|max:500','quantity'=>'required|string','unit_net'=>'required|string','classification'=>'required|in:expense,prepayment,asset,consumable','account_id'=>'required|integer','cost_center_id'=>'nullable|integer']);abort_if(in_array($i['key'],$keys),422);$keys[]=$i['key'];$qty=$this->quantity($i['quantity']);$unit=$this->money($i['unit_net']);$net=CommissionMath::proportion($unit,$qty,1000);abort_unless($net>0,422,'Item value must be at least one minor currency unit.');$this->o()->account($entity,$i['account_id'],$i['classification']==='expense'?'expense':'asset');
                if(!empty($i['cost_center_id']))abort_unless(DB::table('accounting_cost_centers')->where('entity_id',$entity)->where('id',$i['cost_center_id'])->where(fn($x)=>$x->whereNull('exhibition_id')->orWhere('exhibition_id',$v['exhibition_id']))->exists(),422);
                $plan['items'][]=['key'=>$i['key'],'description'=>$i['description'],'quantity_milli'=>$qty,'unit_net_minor'=>$unit,'net_minor'=>$net,'classification'=>$i['classification'],'account_id'=>$i['account_id'],'cost_center_id'=>$i['cost_center_id']??null];$total+=$net;
            }
            $used=0;foreach($this->children($entity,'order','quotation_id',$q->id,$own)as$r)$used+=json_decode($r->plan,true)['net_minor'];abort_unless($used+$total<=json_decode($q->plan,true)['net_minor'],422,'Order exceeds the reviewed supplier quotation.');$plan+=['party_id'=>$p->id,'net_minor'=>$total];return $plan;
        }
        if(in_array($kind,['acceptance','order_cancel','invoice'],true)){
            $parentField=$kind==='invoice'?'acceptance_id':'order_id';$d=$this->validate($d,[$parentField=>'required|integer','items'=>'required|array|min:1|max:50',...($kind==='invoice'?['supplier_invoice_number'=>'required|string|min:1|max:100','due_date'=>'sometimes|required|date_format:Y-m-d','tax_version_id'=>'required|integer','recoverable'=>'required|boolean','discrepancy_id'=>'nullable|integer']:[])]);
            $source=$this->parent($entity,$d[$parentField],$kind==='invoice'?'acceptance':'order',$v,$actor);$plan+=$this->budget($source);$p=$this->party($entity,$source->party_id,$v['exhibition_id'],$actor);$sourceItems=collect(json_decode($source->plan,true)['items'])->keyBy('key');$used=$this->itemUsage($entity,$kind==='invoice'?['invoice']:['acceptance','order_cancel'],$parentField,$source->id,$own);$net=0;$keys=[];
            $override=[];if(!empty($d['discrepancy_id'])){$change=$this->parent($entity,$d['discrepancy_id'],'discrepancy',$v,$actor);$changeData=json_decode($change->input,true);abort_unless((int)$changeData['acceptance_id']===(int)$source->id,422);$override=json_decode($change->plan,true)['unit_prices'];}
            foreach($d['items']as$i){$i=$this->validate($i,['key'=>'required|string','quantity'=>'required|string']);abort_if(in_array($i['key'],$keys),422);$keys[]=$i['key'];$original=$sourceItems[$i['key']]??null;$qty=$this->quantity($i['quantity']);abort_unless($original&&$qty+($used[$i['key']]??0)<=$original['quantity_milli'],422,'Delivery, cancellation or billing exceeds the original matching quantity.');$item=$original;$item['quantity_milli']=$qty;$item['unit_net_minor']=$override[$i['key']]??$item['unit_net_minor'];$item['net_minor']=CommissionMath::proportion($item['unit_net_minor'],$qty,1000);$net+=$item['net_minor'];$plan['items'][]=$item;}
            abort_unless($net>0,422);$plan+=['party_id'=>$p->id,'net_minor'=>$net];if($kind!=='invoice')return $plan;
            if(isset($d['due_date']))abort_unless($d['due_date']>=$v['document_date'],422,'Use the actual original supplier invoice due date.');$number=mb_strtoupper(trim($d['supplier_invoice_number']));$this->identity($entity,$p->id,$v,$d,$own);
            abort_unless($d['supplier_invoice_number']===$number,422,'Use the trimmed uppercase supplier invoice identity.');$tax=$this->tax($entity,$d['tax_version_id'],$v['document_date'],$d['recoverable']);$vat=CommissionMath::proportion($net,CommissionMath::cents($tax->rate),10000);$taxLeft=$vat;
            foreach($plan['items']as$index=>$i){$part=$index===count($plan['items'])-1?$taxLeft:CommissionMath::proportion($vat,$i['net_minor'],max(1,$net));$taxLeft-=$part;$add($i['account_id'],$i['net_minor']+($d['recoverable']?0:$part),0,$i['cost_center_id']);}
            if($d['recoverable'])$add($p->mapping['input_vat_account_id'],$vat,0);$add($p->mapping['payable_account_id'],0,$net+$vat);$plan+=['gross_minor'=>$net+$vat,'vat_minor'=>$vat,'recoverable'=>$d['recoverable'],'supplier_invoice_number'=>$number];
        }elseif($kind==='discrepancy'){
            $d=$this->validate($d,['acceptance_id'=>'required|integer','unit_prices'=>'required|array|min:1|max:50']);$a=$this->parent($entity,$d['acceptance_id'],'acceptance',$v,$actor);$keys=array_column(json_decode($a->plan,true)['items'],'key');$prices=[];foreach($d['unit_prices']as$k=>$price){abort_unless(in_array($k,$keys,true)&&is_string($price),422);$prices[$k]=$this->money($price);}return $plan+['party_id'=>$a->party_id,'unit_prices'=>$prices];
        }elseif(in_array($kind,['advance','payment','allocation','refund','deposit','deposit_refund','deposit_retention'],true)){
            $rules=['amount'=>'required|string'];$rules+=match($kind){'advance'=>['party_id'=>'required|integer'],'payment'=>['invoice_id'=>'required|integer'],'allocation'=>['invoice_id'=>'required|integer','advance_id'=>'required|integer'],'refund'=>['advance_id'=>'required|integer'],'deposit'=>['party_id'=>'required|integer','deposit_account_id'=>'required|integer'],'deposit_refund'=>['deposit_id'=>'required|integer'],'deposit_retention'=>['deposit_id'=>'required|integer','expense_account_id'=>'required|integer']};
            if(in_array($kind,['advance','payment','refund','deposit','deposit_refund'],true))$rules+=['execution_reference'=>'required|string|min:8|max:100'];$d=$this->validate($d,$rules);$amount=$this->money($d['amount']);
            $parent=null;if(isset($d['invoice_id']))$parent=$this->parent($entity,$d['invoice_id'],'invoice',$v,$actor);elseif(isset($d['advance_id']))$parent=$this->parent($entity,$d['advance_id'],['advance','credit'],$v,$actor);elseif(isset($d['deposit_id']))$parent=$this->parent($entity,$d['deposit_id'],'deposit',$v,$actor);$p=$this->party($entity,$parent?->party_id??$d['party_id'],$v['exhibition_id'],$actor);
            if(isset($d['execution_reference']))$this->identity($entity,$p->id,$v,$d,$own);
            if(in_array($kind,['payment','allocation'],true)){abort_unless($amount<=$this->invoiceAvailable($entity,$parent,$own),422,'Settlement exceeds the supplier payable after reserved payments, credits and allocations.');$add($p->mapping['payable_account_id'],$amount,0);}
            if($kind==='allocation'||$kind==='refund'){$advance=$this->parent($entity,$d['advance_id'],['advance','credit'],$v,$actor);abort_unless((int)$advance->party_id===(int)$p->id,422);$available=$this->advanceAvailable($entity,$advance,$own);abort_unless($amount<=$available,422,'Advance settlement/refund exceeds the original remaining advance.');}
            if($kind==='advance'){$add($p->mapping['advance_account_id'],$amount,0);$add($p->mapping['bank_account_id'],0,$amount);}
            if($kind==='payment')$add($p->mapping['bank_account_id'],0,$amount);
            if($kind==='allocation')$add($p->mapping['advance_account_id'],0,$amount);
            if($kind==='refund'){$add($p->mapping['bank_account_id'],$amount,0);$add($p->mapping['advance_account_id'],0,$amount);}
            if($kind==='deposit'){$this->o()->account($entity,$d['deposit_account_id'],'asset','supplier');abort_if(in_array($d['deposit_account_id'],[$p->mapping['advance_account_id'],$p->mapping['bank_account_id'],$p->mapping['payable_account_id']]),422);$add($d['deposit_account_id'],$amount,0);$add($p->mapping['bank_account_id'],0,$amount);$plan['deposit_account_id']=$d['deposit_account_id'];}
            if(in_array($kind,['deposit_refund','deposit_retention'],true)){$prior=$this->total($entity,['deposit_refund','deposit_retention'],'deposit_id',$parent->id,$own);$orig=json_decode($parent->plan,true);abort_unless($amount<=$orig['gross_minor']-$prior,422,'Refund/retention exceeds the original refundable deposit.');if($kind==='deposit_retention'){$this->o()->account($entity,$d['expense_account_id'],'expense');$add($d['expense_account_id'],$amount,0);}else $add($p->mapping['bank_account_id'],$amount,0);$add($orig['deposit_account_id'],0,$amount);}
            $plan+=['party_id'=>$p->id,'gross_minor'=>$amount];
        }elseif($kind==='credit'){
            app(AccountingRecognition::class)->guardPurchase($entity,(int)($d['invoice_id']??0),$v['accounting_date']);
            $d=$this->validate($d,['invoice_id'=>'required|integer','amount'=>'required|string','acquisition_return_id'=>'nullable|integer']);app(AccountingLifecycle::class)->guardPurchase($entity,(int)($d['invoice_id']??0),isset($d['acquisition_return_id'])?(int)$d['acquisition_return_id']:null,$d['amount']??null,$actor,$own);$invoice=$this->parent($entity,$d['invoice_id'],'invoice',$v,$actor);$plan+=$this->budget($invoice);$p=$this->party($entity,$invoice->party_id,$v['exhibition_id'],$actor);$original=json_decode($invoice->plan,true);if(isset($original['historical_tax_account_id'])){foreach([...array_column($original['lines'],'account_id'),$original['historical_tax_account_id']]as$account)abort_if(in_array((int)$account,[(int)$p->mapping['bank_account_id'],...app(AccountingLifecycle::class)->cashAccounts($entity)],true),409,'Historical credit mappings cannot become cash accounts.');$p->mapping['input_vat_account_id']=$original['historical_tax_account_id'];}$amount=$this->money($d['amount']);$credited=$this->total($entity,['credit'],'invoice_id',$invoice->id,$own)+($original['historical_credited_minor']??0);abort_unless($credited+$amount<=$original['gross_minor'],422,'Credit exceeds the original supplier invoice.');$toAp=min($amount,$this->invoiceAvailable($entity,$invoice,$own));$toAdvance=$amount-$toAp;
            $net=CommissionMath::proportion($original['net_minor'],$credited+$amount,$original['gross_minor'])-CommissionMath::proportion($original['net_minor'],$credited,$original['gross_minor']);$vat=$amount-$net;$add($p->mapping['payable_account_id'],$toAp,0);$add($p->mapping['advance_account_id'],$toAdvance,0);
            $basis=$original['recoverable']?$net:$amount;$remaining=$basis;$costs=array_values(array_filter($original['lines'],fn($l)=>(int)$l['account_id']!==(int)$p->mapping['input_vat_account_id']&&AccountingLedger::minor($l['debit'])>0));$used=[];
            foreach($this->children($entity,'credit','invoice_id',$invoice->id,$own)as$prior)foreach(json_decode($prior->plan,true)['cost_reversals']??[]as$c){$key=$c['account_id'].':'.($c['cost_center_id']??0);$used[$key]=($used[$key]??0)+$c['minor'];}
            $available=[];foreach($costs as$l){$key=$l['account_id'].':'.($l['cost_center_id']??0);$available[$key]=($available[$key]??0)+AccountingLedger::minor($l['debit']);}
            foreach($available as$key=>$value)$available[$key]-=$used[$key]??0;if(!empty($d['acquisition_return_id'])){$return=app(AccountingAcquisitionReturns::class)->credit($entity,$invoice->id,$d['acquisition_return_id'],$d['amount'],$actor,$own);$rp=$return['plan'];abort_unless($rp['credit_basis_minor']===$basis&&$rp['credited_before_minor']===$credited&&$rp['supplier_credit_reference']===$v['reference']&&$return['source']->accounting_date===$v['accounting_date']&&(int)$return['source']->period_id===(int)$v['period_id']&&(int)$return['source']->policy_id===(int)$v['policy_id'],409,'Credit and acquisition return must retain matching basis, source reference and accounting boundary.');$key=$rp['original_cost_account_id'].':'.($rp['original_cost_center_id']??0);abort_unless(($available[$key]??0)>=$basis,422,'Original acquisition cost capacity changed.');$available=[$key=>$basis];$plan['acquisition_return_id']=$return['id'];$plan['acquisition_return_sha256']=$return['source']->plan_sha256;}$total=array_sum($available);abort_unless($remaining<=$total,422);$plan['cost_reversals']=[];
            foreach($available as$key=>$capacity){$part=min($capacity,CommissionMath::proportion($remaining,$capacity,max(1,$total)));$remaining-=$part;$total-=$capacity;[$account,$center]=array_map('intval',explode(':',$key));$add($account,0,$part,$center?:null);$plan['cost_reversals'][]=['account_id'=>$account,'cost_center_id'=>$center?:null,'minor'=>$part];}abort_unless($remaining===0,422);
            if($original['recoverable'])$add($p->mapping['input_vat_account_id'],0,$vat);$plan+=['party_id'=>$p->id,'gross_minor'=>$amount,'net_minor'=>$net,'vat_minor'=>$vat,'to_ap_minor'=>$toAp,'to_advance_minor'=>$toAdvance,'recoverable'=>$original['recoverable']];
        }elseif($kind==='direct_expense'){
            $d=$this->validate($d,['party_id'=>'required|integer','supplier_invoice_number'=>'required|string|min:1|max:100','net'=>'required|string','tax_version_id'=>'required|integer','recoverable'=>'required|boolean','expense_account_id'=>'required|integer','budget_id'=>'nullable|integer','budget_line_code'=>'nullable|string|max:30','execution_reference'=>'required|string|min:8|max:100']);$plan+=app(AccountingBudgets::class)->purchaseLink($entity,$v['exhibition_id'],$d,$actor)??[];$p=$this->party($entity,$d['party_id'],$v['exhibition_id'],$actor);$this->o()->account($entity,$d['expense_account_id'],'expense');$tax=$this->tax($entity,$d['tax_version_id'],$v['document_date'],$d['recoverable']);$net=$this->money($d['net']);$vat=CommissionMath::proportion($net,CommissionMath::cents($tax->rate),10000);
            abort_unless($d['supplier_invoice_number']===mb_strtoupper(trim($d['supplier_invoice_number'])),422);$this->identity($entity,$p->id,$v,$d,$own);$add($d['expense_account_id'],$net+($d['recoverable']?0:$vat),0);if($d['recoverable'])$add($p->mapping['input_vat_account_id'],$vat,0);$add($p->mapping['bank_account_id'],0,$net+$vat);$plan+=['party_id'=>$p->id,'gross_minor'=>$net+$vat,'net_minor'=>$net,'vat_minor'=>$vat,'recoverable'=>$d['recoverable']];
        }
        if($lines){$this->pending($entity,$plan['party_id'],$own);$this->o()->permission($actor,'purchases',in_array($kind,['advance','payment','refund','direct_expense','deposit','deposit_refund'],true)?'pay':'prepare');}
        $plan['lines']=$lines;return $plan;
    }
    private function identity(int $entity,int $party,array $v,array $data,?int $own):void
    {
        foreach(['supplier_invoice_number','execution_reference']as$key){if(!isset($data[$key]))continue;
            $q=DB::table('accounting_operations')->where('entity_id',$entity)->when($own,fn($q)=>$q->where('id','<>',$own));
            if($key==='supplier_invoice_number')$q->where('party_id',$party)->whereIn('kind',['invoice','direct_expense']);
            $prior=$q->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(`input`,'$.".$key."')) = ?",[$data[$key]])->orderByDesc('id')->lockForUpdate()->first();
            if($prior)abort_unless(in_array($prior->status,['rejected','voided'],true)&&(int)($v['replaces_id']??0)===(int)$prior->id,409,'External invoice or execution identity is already represented; replace its retained rejected/voided source explicitly.');
        }
    }
    private function tax(int $entity,int $id,string $date,bool $recoverable):object{$t=DB::table('accounting_tax_code_versions')->where('entity_id',$entity)->where('id',$id)->first();abort_unless($t&&(int)(app(AccountingGovernance::class)->effective('tax',$entity,$date,$t->code)?->id??0)===$id&&(!$recoverable||$t->input_recoverable),422,'Use effective approved tax treatment and explicit supported input recoverability.');return $t;}
    private function pending(int $entity,int $party,?int $own):void{foreach(DB::table('accounting_operations')->where('entity_id',$entity)->where('party_id',$party)->where('status','approved')->when($own,fn($q)=>$q->where('id','<>',$own))->lockForUpdate()->get()as$r)if($r->journal_id)abort_unless($this->o()->posted($r),409,'Post or independently void earlier supplier financial documents first.');}
    public function invoiceAvailable(int $entity,object $invoice,?int $own=null):int{return json_decode($invoice->plan,true)['gross_minor']-(json_decode($invoice->plan,true)['historical_credited_minor']??0)-(json_decode($invoice->plan,true)['historical_settled_minor']??0)-$this->total($entity,['payment','allocation'],'invoice_id',$invoice->id,$own)-array_sum(array_map(fn($r)=>json_decode($r->plan,true)['to_ap_minor'],$this->children($entity,'credit','invoice_id',$invoice->id,$own)));}
    public function advanceAvailable(int $entity,object $advance,?int $own=null):int{$p=json_decode($advance->plan,true);return ($advance->kind==='credit'?$p['to_advance_minor']:$p['gross_minor'])-$this->total($entity,['allocation','refund'],'advance_id',$advance->id,$own);}
    public function approved(object $r,object $actor):void
    {
        $p=json_decode($r->plan,true);
        if($r->kind==='supplier'){$d=$p['supplier'];$id=DB::table('accounting_operating_parties')->insertGetId(['entity_id'=>$r->entity_id,'kind'=>'supplier','code'=>$d['code'],'name'=>$d['name'],'registration'=>mb_strtoupper(trim($d['registration'])),'setup_id'=>$r->id,'profile'=>json_encode(array_intersect_key($d,array_flip(['payable_account_id','advance_account_id','bank_account_id','input_vat_account_id']))),'created_by'=>$r->created_by,'created_at'=>now()]);DB::table('accounting_party_exhibitions')->insert(['party_id'=>$id,'exhibition_id'=>$r->exhibition_id]);DB::table('accounting_operations')->where('id',$r->id)->update(['party_id'=>$id]);}
        if($r->kind==='supplier_scope')DB::table('accounting_party_exhibitions')->insert(['party_id'=>$r->party_id,'exhibition_id'=>$r->exhibition_id]);
        if($r->kind==='void'){$source=DB::table('accounting_operations')->where('id',$p['source_id'])->lockForUpdate()->firstOrFail();if($source->journal_id)DB::table('accounting_journals')->where('id',$source->journal_id)->update(['status'=>'voided','updated_at'=>now()]);DB::table('accounting_operations')->where('id',$source->id)->update(['status'=>'voided','void_operation_id'=>$r->id]);}
    }
    public function availableItems(object $source):array
    {
        $items=json_decode($source->plan,true)['items']??[];
        if(!in_array($source->kind,['order','acceptance'],true))return $items;
        $used=$this->itemUsage($source->entity_id,$source->kind==='order'?['acceptance','order_cancel']:['invoice'],$source->kind==='order'?'order_id':'acceptance_id',$source->id);
        foreach($items as&$item)$item['available_quantity_milli']=max(0,$item['quantity_milli']-($used[$item['key']]??0));return $items;
    }
}
