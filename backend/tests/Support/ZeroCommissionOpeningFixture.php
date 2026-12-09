<?php
namespace Tests\Support;

/** Original employee lots are fully paid before adoption; never a production seeder. */
class ZeroCommissionOpeningFixture extends JointOpeningFixture
{
 public function __construct(string $entityCode='SYNTH_SALES',string $allocated='1140'){
    $previousClock=\Illuminate\Support\Carbon::getTestNow();\Illuminate\Support\Carbon::setTestNow('2026-12-08 12:00:00');try{parent::__construct($entityCode,$allocated,$entityCode==='SYNTH_SALES'?null:'Synthetic settled joint');
    $this->command('approve','50');$this->command('payout','150');
    $mapping=$this->reviewInput['lines'][3]['commission_opening'];
    $this->reviewInput['lines'][0]['customer_opening']['zero_commission_opening']=$mapping;
    unset($this->reviewInput['lines'][3]);$this->reviewInput['lines']=array_values($this->reviewInput['lines']);
    $this->reviewInput['lines'][3]['debit']='3270';
    $this->reviewInput['statement_reference']='Synthetic original customer and fully settled employee closing statement';
    $this->reviewInput['statement_sha256']=hash('sha256','synthetic settled employee closing');}finally{\Illuminate\Support\Carbon::setTestNow($previousClock);}
 }
}
