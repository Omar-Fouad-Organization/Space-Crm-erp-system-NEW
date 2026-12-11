<?php
namespace Tests\Support;
class PostCutoverFixture extends JointOpeningFixture
{
 public function __construct(string $entityCode='SYNTH_POST',?string $label=null){parent::__construct($entityCode,'3420',$label??'Synthetic post-cutover');config(['accounting.post_invoice_prices_enabled'=>true,'accounting.prospective_policies_enabled'=>true]);$this->reviewInput['lines'][0]['customer_opening']['invoice_number']='SYNTH-POST-ORIGINAL-001';}
}
