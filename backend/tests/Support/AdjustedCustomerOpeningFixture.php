<?php
namespace Tests\Support;
use App\Services\WorkflowService;
use Illuminate\Support\Carbon;

class AdjustedCustomerOpeningFixture extends CustomerOpeningFixture
{
 public array $originalAdjustments=[];
 public function __construct(string $allocated='3420',string $entityCode='SYNTH_SALES',?string $fixtureLabel=null){
    parent::__construct($allocated,$entityCode,$fixtureLabel);config(['accounting.historical_adjustments_enabled'=>true]);
    Carbon::setTestNow('2026-12-04 12:00:00');
    try{foreach([['credit_note','2280'],['refund','1140'],['payment_terms',null]]as[$kind,$amount]){
        $input=['kind'=>$kind,'deal_id'=>$this->deal,'reason'=>'Synthetic original independently approved financial correction'];
        if($kind==='refund')$input['payment_id']=$this->historicalPayment;else $input['payment_schedule_id']=$this->schedule;
        if($amount)$input['amount']=$amount;else $input['payload']=['due_date'=>'2026-12-20'];
        $w=app(WorkflowService::class)->request($input,$this->maker);app(WorkflowService::class)->review($w['id'],['decision'=>'approved','review_note'=>'Synthetic original independent bank and commercial review'],$this->reviewer);
        $this->originalAdjustments[]=['workflow_id'=>$w['id'],'occurred_on'=>'2026-12-04','reference'=>'SYNTH-ORIGINAL-'.$kind,'evidence_reference'=>'Synthetic private original approved correction evidence'];
    }}finally{Carbon::setTestNow();}
    $this->reviewInput['lines'][0]['customer_opening']['prior_adjustments']=$this->originalAdjustments;
    $this->reviewInput['lines'][0]['customer_opening']['invoice_number']='SYNTH-ADJUSTED-ORIGINAL-001';
    $this->reviewInput['lines'][0]['debit']='5700';
    $this->reviewInput['lines'][1]['credit']='7000';
    $this->reviewInput['lines'][2]['credit']='980';$this->reviewInput['lines'][3]['debit']='2280';
 }
}
