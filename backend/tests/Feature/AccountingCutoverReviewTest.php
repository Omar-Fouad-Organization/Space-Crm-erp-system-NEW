<?php
namespace Tests\Feature;
use App\Services\{AccountingCutoverReview,CrmService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SalesLedgerFixture;
use Tests\TestCase;
class AccountingCutoverReviewTest extends TestCase {
 use RefreshDatabase;
 private function input(SalesLedgerFixture $f):array{return ['command_key'=>(string)Str::uuid(),'cutover_date'=>'2027-01-01','mode'=>'openings_only','statement_reference'=>'Synthetic privately retained closing statement','statement_sha256'=>hash('sha256','Synthetic closing statement bytes'),'reason'=>'Synthetic finance owner reviewed opening plan','lines'=>[['source_key'=>'SYNTH-BANK','account_id'=>$f->accounts['1010'],'debit'=>'1000','credit'=>'0'],['source_key'=>'SYNTH-CAPITAL','account_id'=>$f->accounts['3100'],'debit'=>'0','credit'=>'1000']]];}
 public function test_repeatable_balanced_review_changes_no_business_books_or_cutover_date():void{
    $f=new SalesLedgerFixture;config(['accounting.cutover_review_enabled'=>true]);$s=app(AccountingCutoverReview::class);$v=$this->input($f);
    $before=[];foreach(['accounting_entities','clients','deals','payments','commissions','accounting_journals','accounting_outbox']as$t)$before[$t]=hash('sha256',DB::table($t)->orderBy('id')->get()->toJson());
    $id=$s->prepare($f->entity,$v,$f->maker);$this->assertSame($id,$s->prepare($f->entity,$v,$f->maker));$this->assertSame($id,$s->prepare($f->entity,[...$v,'command_key'=>(string)Str::uuid()],$f->maker));$s->review($f->entity,$id,$f->reviewer);$s->review($f->entity,$id,$f->reviewer);
    $r=DB::table('accounting_cutover_reviews')->find($id);$report=json_decode($r->report,true);$this->assertTrue($report['balanced']);$this->assertFalse($report['posting_supported']);$this->assertSame('reviewed',$r->status);
    foreach($before as$t=>$h)$this->assertSame($h,hash('sha256',DB::table($t)->orderBy('id')->get()->toJson()),$t);
    try{DB::table('accounting_cutover_reviews')->where('id',$id)->update(['statement_reference'=>'Changed historical evidence']);$this->fail('Reviewed evidence overwritten');}catch(\Illuminate\Database\QueryException $e){$this->assertStringContainsString('immutable',$e->getMessage());}
 }
 public function test_unbalanced_duplicate_and_unsupported_history_are_per_record_blockers():void{
    $f=new SalesLedgerFixture;config(['accounting.cutover_review_enabled'=>true]);$s=app(AccountingCutoverReview::class);$v=$this->input($f);$v['mode']='transaction_history';$v['lines'][1]['credit']='999';$v['lines'][1]['source_key']='SYNTH-BANK';
    $id=$s->prepare($f->entity,$v,$f->maker);$r=DB::table('accounting_cutover_reviews')->find($id);$report=json_decode($r->report,true);$this->assertFalse($report['balanced']);$this->assertSame('blocked',$report['rows'][1]['status']);$this->assertCount(3,$report['blockers']);
    $this->actingAs($f->reviewer)->postJson('/api/accounting/'.$f->entity.'/cutover-reviews/'.$id.'/review')->assertUnprocessable();$this->assertSame(0,DB::table('accounting_journals')->count());
 }
 public function test_changed_historical_receipt_requires_a_fresh_review_snapshot():void{
    $f=new SalesLedgerFixture;config(['accounting.cutover_review_enabled'=>true]);$s=app(AccountingCutoverReview::class);$v=$this->input($f);$deal=DB::table('deals')->find($f->deal);$v['lines'][0]=['source_key'=>'SYNTH-AR','account_id'=>$f->accounts['1100'],'debit'=>'1000','credit'=>'0','client_id'=>$deal->client_id,'deal_id'=>$f->deal];$id=$s->prepare($f->entity,$v,$f->maker);
    $f->payment('100');$this->actingAs($f->reviewer)->postJson('/api/accounting/'.$f->entity.'/cutover-reviews/'.$id.'/review')->assertStatus(409);$this->assertSame('draft',DB::table('accounting_cutover_reviews')->find($id)->status);
 }
 public function test_malformed_money_is_retained_as_a_blocked_preview_row_without_import():void{
    $f=new SalesLedgerFixture;config(['accounting.cutover_review_enabled'=>true]);$s=app(AccountingCutoverReview::class);$v=$this->input($f);$v['lines'][0]['debit']='1.001';$id=$s->prepare($f->entity,$v,$f->maker);$r=DB::table('accounting_cutover_reviews')->find($id);$report=json_decode($r->report,true);$this->assertSame('blocked',$report['rows'][0]['status']);$this->assertSame('1.001',json_decode($r->opening_lines,true)[0]['debit']);$this->assertFalse($report['posting_supported']);$this->assertSame(0,DB::table('accounting_journals')->count());
 }
 public function test_large_opening_totals_keep_exact_minor_units_across_json():void{
    $f=new SalesLedgerFixture;config(['accounting.cutover_review_enabled'=>true]);$s=app(AccountingCutoverReview::class);$v=$this->input($f);$v['lines']=[];
    for($i=0;$i<10;$i++){$v['lines'][]=['source_key'=>'SYNTH-BANK-'.$i,'account_id'=>$f->accounts['1010'],'debit'=>'9999999999999.99','credit'=>'0'];$v['lines'][]=['source_key'=>'SYNTH-CAPITAL-'.$i,'account_id'=>$f->accounts['3100'],'debit'=>'0','credit'=>'9999999999999.99'];}
    $id=$s->prepare($f->entity,$v,$f->maker);$report=json_decode(DB::table('accounting_cutover_reviews')->find($id)->report,true);$this->assertSame('9999999999999990',$report['debit_minor']);$this->assertSame('9999999999999990',$report['credit_minor']);$this->assertTrue($report['balanced']);
 }
}
