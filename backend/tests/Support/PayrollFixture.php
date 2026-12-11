<?php
namespace Tests\Support;
use App\Services\{AccountingOperations,AccountingLedger,CrmService};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
/** Guarded synthetic payroll/commission cohort; never an operational seeder. */
class PayrollFixture extends HistoricalCommissionFixture
{
    public int $employee;public int $party;public int $contract;public int $expo;
    public function __construct(string $code='SYNTH_PAYROLL',bool $overpaid=false,string $salaryOpening='0')
    {
        parent::__construct($overpaid,$code,'Synthetic payroll');$salaryMinor=\App\Services\AccountingLedger::minor($salaryOpening);if($salaryMinor>0){$this->accounts['W2390']=app(AccountingLedger::class)->configure($this->entity,'accounts',['code'=>'W2390','name'=>'Synthetic salary opening suspense','type'=>'liability','normal_balance'=>'credit','posting'=>true],$this->maker);$this->reviewInput['lines'][]=['source_key'=>'SYNTH-SALARY-OPENING','account_id'=>$this->accounts['W2390'],'debit'=>'0','credit'=>$salaryOpening];$this->reviewInput['lines'][]=['source_key'=>'SYNTH-SALARY-OPENING-BANK','account_id'=>$this->accounts['1010'],'debit'=>$salaryOpening,'credit'=>'0'];}$this->adopt();config(['accounting.operations_enabled'=>true,'accounting.payroll_enabled'=>true]);$l=app(AccountingLedger::class);$maps=[];
        foreach(['W5100'=>['expense','debit',null],'W2400'=>['liability','credit','employee'],'W2500'=>['liability','credit',null]]as$c=>[$type,$normal,$control])$maps[$c]=$l->configure($this->entity,'accounts',['code'=>$c,'name'=>'Synthetic '.$c,'type'=>$type,'normal_balance'=>$normal,'posting'=>true,'control_ledger'=>$control],$this->maker);$this->accounts+=$maps;
        $this->employee=app(CrmService::class)->save('employees',['name'=>'Synthetic payroll employee','user_id'=>$this->maker->id,'department'=>'Synthetic sales','position'=>'Synthetic seller','hire_date'=>'2026-01-01','salary'=>'1000','currency'=>'EGP','status'=>'active'],$this->maker)['id'];$this->expo=DB::table('deals')->find($this->deal)->exhibition_id;
        $setup=$this->source('employee_setup',['employee_id'=>$this->employee,'code'=>'SYNTH_PAYROLL_EMPLOYEE','expense_account_id'=>$maps['W5100'],'payable_account_id'=>$maps['W2400'],'bank_account_id'=>$this->accounts['1010'],'deduction_account_id'=>$maps['W2500']]);$this->party=DB::table('accounting_operations')->find($setup)->party_id;$this->contract=$this->source('contract',['employee_id'=>$this->employee,'party_id'=>$this->party,'base_salary'=>'1000','effective_month'=>'2026-01']);
    }
    public function header(array $data):array{return ['command_key'=>(string)Str::uuid(),'exhibition_id'=>$this->expo,'period_id'=>$this->period,'policy_id'=>$this->policy,'document_date'=>'2026-12-09','accounting_date'=>'2026-12-09','reference'=>'SYNTH-PAYROLL-'.Str::uuid(),'reason'=>'Synthetic independently reviewed salary and explicit variables','evidence_reference'=>'Synthetic private salary contract and execution evidence','data'=>$data];}
    public function source(string $kind,array $data):int{$s=app(AccountingOperations::class);$id=$s->prepare($this->entity,'payroll',$kind,$this->header($data),$this->maker);$s->review($this->entity,$id,['decision'=>'approved','review_note'=>'Synthetic independent owner verifies payroll evidence'],$this->reviewer);$r=DB::table('accounting_operations')->find($id);if($r->journal_id)$this->post($r->journal_id);return $id;}
}
