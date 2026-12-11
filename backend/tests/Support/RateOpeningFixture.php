<?php
namespace Tests\Support;
use App\Services\{WorkflowService,AccountingOpeningAmendments};
use Illuminate\Support\{Carbon};
use Illuminate\Support\Facades\DB;
class RateOpeningFixture extends JointOpeningFixture
{
 public function __construct(string $entityCode='SYNTH_SALES',?string $fixtureLabel=null){
    Carbon::setTestNow('2026-12-04 12:00:00');try{parent::__construct($entityCode,'3420',$fixtureLabel);}finally{Carbon::setTestNow();}
    config(['accounting.historical_adjustments_enabled'=>true,'accounting.historical_amendments_enabled'=>true]);
    Carbon::setTestNow('2026-12-05 12:00:00');try{$s=app(WorkflowService::class);$r=$s->request(['kind'=>'commission_rate','deal_id'=>$this->deal,'reason'=>'Synthetic historical prospective rate amendment retaining earned lots','payload'=>['commission_percentage'=>'6']],$this->maker);$s->review($r['id'],['decision'=>'approved','review_note'=>'Synthetic independently approved original prospective rate version'],$this->reviewer);}finally{Carbon::setTestNow();}
    $w=DB::table('workflow_requests')->find($r['id']);$this->reviewInput['lines'][0]['customer_opening']['prior_adjustments']=[['workflow_id'=>$w->id,'occurred_on'=>'2026-12-05','reference'=>'SYNTH-ORIGINAL-RATE','evidence_reference'=>'Synthetic original approved future-cash rate and native version evidence',...app(AccountingOpeningAmendments::class)->suggestions($w)]];
    $this->reviewInput['lines'][0]['customer_opening']['invoice_number']='SYNTH-RATE-ORIGINAL-001';
 }
}
