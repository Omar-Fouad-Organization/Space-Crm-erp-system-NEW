<?php
namespace Tests\Support;
use App\Services\{AccountingLedger,AccountingCutoverReview,AccountingOpeningPosting};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
class HistoricalOperatingFixture extends PurchasingFixture {
 public array $lines;
 public function __construct(){parent::__construct('SYNTH_HIST_OPERATING');config(['accounting.lifecycle_enabled'=>true,'accounting.historical_operating_enabled'=>true,'accounting.cutover_review_enabled'=>true,'accounting.historical_opening_enabled'=>true]);DB::table('accounting_entities')->where('id',$this->entity)->update(['cutover_date'=>null,'cutover_approved_at'=>null]);$this->lines=[
  ['source_key'=>'OLD-INVOICE','account_id'=>$this->accounts['210S'],'debit'=>'0','credit'=>'60','operating_opening'=>$this->invoiceSchedule()],
  ['source_key'=>'OLD-ADVANCE','account_id'=>$this->accounts['130S'],'debit'=>'20','credit'=>'0','operating_opening'=>$this->cashSchedule('advance')],
  ['source_key'=>'OLD-DEPOSIT','account_id'=>$this->accounts['130D'],'debit'=>'10','credit'=>'0','operating_opening'=>$this->cashSchedule('deposit')],
  ['source_key'=>'OLD-ASSET','account_id'=>$this->accounts['1700'],'debit'=>'100','credit'=>'0','operating_opening'=>$this->assetSchedule()],
  ['source_key'=>'OLD-DEPRECIATION','account_id'=>$this->accounts['1710'],'debit'=>'0','credit'=>'40'],
  ['source_key'=>'ACTUAL-CLOSING-EQUITY','account_id'=>$this->accounts['3200'],'debit'=>'0','credit'=>'30'],
 ];}
 public function commonHistory(string $ref):array{return ['exhibition_id'=>$this->expo,'original_reference'=>$ref,'original_date'=>'2026-12-01','evidence_reference'=>'Synthetic actual original supplier or fixed asset closing schedule'];}
 public function invoiceSchedule():array{return ['kind'=>'invoice','party_id'=>$this->supplier,...$this->commonHistory('SYNTH-ORIGINAL-SUPPLIER-INVOICE'),'net'=>'100','vat'=>'0','credited_gross'=>'10','credited_net'=>'10','settled_gross'=>'30','due_date'=>'2026-12-06','recoverable'=>false,'credit_account_id'=>$this->accounts['P5900'],'tax_adjustment_account_id'=>$this->accounts['120V']];}
 public function cashSchedule(string $kind):array{return ['kind'=>$kind,'party_id'=>$this->supplier,...$this->commonHistory('SYNTH-ORIGINAL-'.strtoupper($kind)),'original_amount'=>$kind==='advance'?'30':'15','previously_used'=>$kind==='advance'?'10':'5',...($kind==='deposit'?['deposit_account_id'=>$this->accounts['130D']]:[])];}
 public function assetSchedule():array{return ['kind'=>'asset',...$this->commonHistory('SYNTH-ORIGINAL-ASSET-INVOICE'),'code'=>'SYNTH-OLD-ASSET','cost'=>'100','accumulated_depreciation'=>'40','residual'=>'0','remaining_days'=>3,'available_on'=>'2026-12-02','asset_account_id'=>$this->accounts['1700'],'depreciation_account_id'=>$this->accounts['1710'],'expense_account_id'=>$this->accounts['5700']];}
 public function reviewInput():array{return ['command_key'=>(string)Str::uuid(),'cutover_date'=>'2026-12-08','mode'=>'openings_only','statement_reference'=>'Synthetic reviewed original supplier and asset closing TB','statement_sha256'=>hash('sha256',json_encode($this->lines)),'reason'=>'Synthetic closing facts; no original cost, tax or cash replay','lines'=>$this->lines];}
 public function adopt(bool $post=true):array{$c=app(AccountingCutoverReview::class);$r=$c->prepare($this->entity,$this->reviewInput(),$this->maker);$c->review($this->entity,$r,$this->reviewer);$o=app(AccountingOpeningPosting::class)->prepare($this->entity,['command_key'=>(string)Str::uuid(),'review_id'=>$r,'period_id'=>$this->period,'policy_id'=>$this->policy,'scope_acknowledgment'=>'reviewed_financial_openings','backup_reference'=>'Synthetic isolated original backup reference','backup_sha256'=>hash('sha256','synthetic backup'),'restore_reference'=>'Synthetic isolated original restore reference','restore_sha256'=>hash('sha256','synthetic restore')],$this->maker);$j=DB::table('accounting_opening_postings')->find($o)->journal_id;if($post)$this->post($j);return DB::table('accounting_operations')->where('entity_id',$this->entity)->whereJsonContains('input->historical_opening',true)->pluck('id','kind')->all()+['opening'=>$o,'journal'=>$j,'review'=>$r];}
}
