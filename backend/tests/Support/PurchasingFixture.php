<?php
namespace Tests\Support;
use App\Services\{AccountingLedger,AccountingGovernance,AccountingOperations};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PurchasingFixture extends SalesLedgerFixture
{
    public int $expo;public int $supplier;public int $purchaseTax;
    public function __construct(string $code='SYNTH_PURCHASE')
    {
        parent::__construct([],'0',$code,'Synthetic purchasing');config(['accounting.operations_enabled'=>true]);$this->expo=DB::table('deals')->find($this->deal)->exhibition_id;
        foreach(['210S'=>['liability','credit','supplier'],'130S'=>['asset','debit','supplier'],'130D'=>['asset','debit','supplier'],'120V'=>['asset','debit',null],'P5900'=>['expense','debit',null],'120P'=>['asset','debit',null]]as$c=>[$type,$normal,$control])$this->accounts[$c]=app(AccountingLedger::class)->configure($this->entity,'accounts',['code'=>(string)$c,'name'=>'Synthetic '.$c,'type'=>$type,'normal_balance'=>$normal,'posting'=>true,'control_ledger'=>$control],$this->maker);
        $g=app(AccountingGovernance::class);$this->purchaseTax=$g->taxDraft($this->entity,['code'=>'SYNTH_INPUT_ZERO','name'=>'Synthetic configured zero tax','treatment'=>'exempt','rate'=>'0','input_recoverable'=>false,'effective_from'=>'2026-01-01','change_reason'=>'Synthetic test treatment, not a production tax assumption'],$this->maker);$g->approve($this->entity,$this->purchaseTax,'tax',$this->reviewer);
        $id=$this->source('supplier',['code'=>'SYNTH_VENDOR','name'=>'Synthetic supplier','registration'=>'SYNTH-REG-001','payable_account_id'=>$this->accounts['210S'],'advance_account_id'=>$this->accounts['130S'],'bank_account_id'=>$this->accounts['1010'],'input_vat_account_id'=>$this->accounts['120V']]);$this->supplier=DB::table('accounting_operations')->find($id)->party_id;
    }
    public function header(array $data):array{return ['command_key'=>(string)Str::uuid(),'exhibition_id'=>$this->expo,'period_id'=>$this->period,'policy_id'=>$this->policy,'document_date'=>'2026-12-09','accounting_date'=>'2026-12-09','reference'=>'SYNTH-'.Str::uuid(),'reason'=>'Synthetic independently reviewed supplier source','evidence_reference'=>'Synthetic private signed source and actual execution evidence','data'=>$data];}
    public function prepareSource(string $kind,array $data):int{return app(AccountingOperations::class)->prepare($this->entity,'purchases',$kind,$this->header($data),$this->maker);}
    public function source(string $kind,array $data):int{$id=$this->prepareSource($kind,$data);$this->approveSource($id);return $id;}
    public function approveSource(int $id):void{app(AccountingOperations::class)->review($this->entity,$id,['decision'=>'approved','review_note'=>'Synthetic independent designated owner verifies original evidence'],$this->reviewer);$r=DB::table('accounting_operations')->find($id);if($r->journal_id)$this->post($r->journal_id);}
    public function order(string $quantity='3',string $unit='50000'):int{$request=$this->source('request',['estimate'=>'150000','description'=>'Synthetic hall service procurement','budget_reference'=>'Synthetic approved hall allowance']);$q=$this->source('quotation',['request_id'=>$request,'party_id'=>$this->supplier,'net'=>'150000']);return $this->source('order',['quotation_id'=>$q,'items'=>[['key'=>'HALL','description'=>'Synthetic hall service','quantity'=>$quantity,'unit_net'=>$unit,'classification'=>'expense','account_id'=>$this->accounts['P5900']]]]);}
    public function purchaseInvoice(int $order,string $quantity='3',string $number='SYNTH-SUPPLIER-INVOICE'):int{$a=$this->source('acceptance',['order_id'=>$order,'items'=>[['key'=>'HALL','quantity'=>$quantity]]]);return $this->source('invoice',['acceptance_id'=>$a,'items'=>[['key'=>'HALL','quantity'=>$quantity]],'supplier_invoice_number'=>$number,'tax_version_id'=>$this->purchaseTax,'recoverable'=>false]);}
}
