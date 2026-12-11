<?php
namespace Tests\Feature;
use App\Services\{AccountingOperations,AccountingReports,AccountingStatementExports,AccountingLedger};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SalesLedgerFixture;
use Tests\TestCase;
class AccountingPresentationTest extends TestCase {
 use RefreshDatabase;
 private function data($f,array $extra=[]):array {
  $maps=DB::table('accounting_accounts')->where('entity_id',$f->entity)->where('posting',true)->whereIn('type',['asset','liability'])->orderBy('id')->get()->map(fn($a)=>['account_id'=>$a->id,'classification'=>$a->type==='asset'?'current_asset':($a->code==='2300'?'noncurrent_liability':'current_liability')])->all();
  return [...['effective_on'=>'2026-12-09','mappings'=>$maps,'disclosures'=>[['title'=>'Synthetic management basis','title_ar'=>'أساس إداري صناعي','text'=>'Synthetic reviewed disclosure, never statutory certification.','text_ar'=>'إيضاح صناعي مراجع وليس اعتماداً قانونياً.']]],...$extra];
 }
 private function header($f,array $data):array{return ['command_key'=>(string)Str::uuid(),'exhibition_id'=>null,'period_id'=>$f->period,'policy_id'=>$f->policy,'document_date'=>'2026-12-09','accounting_date'=>'2026-12-09','reference'=>'SYNTH-PRESENTATION-'.Str::uuid(),'reason'=>'Synthetic complete account presentation, no changes to original books','evidence_reference'=>'Synthetic owner approved classification and disclosures schedule','data'=>$data];}
 private function source($f,array $data):int {
  $s=app(AccountingOperations::class);$id=$s->prepare($f->entity,'lifecycle','statement_policy',$this->header($f,$data),$f->maker);$s->review($f->entity,$id,['decision'=>'approved','review_note'=>'Synthetic independent finance owner reviews every account and disclosure'],$f->reviewer);return $id;
 }
 public function test_complete_reviewed_presentation_and_bilingual_exports_preserve_all_posted_balances():void {
  $f=new SalesLedgerFixture;$f->invoice($f->enroll());config(['accounting.operations_enabled'=>true,'accounting.lifecycle_enabled'=>true]);$before=DB::table('accounting_journal_lines')->get()->toJson();$id=$this->source($f,$this->data($f));$query=['from'=>'2026-12-08','to'=>'2026-12-10'];$r=app(AccountingReports::class)->statements($f->entity,$query,$f->maker);
  $this->assertSame('reviewed',$r['presentation']['status']);$this->assertSame($id,$r['presentation']['version_id']);$this->assertSame('10260.00',$r['presentation']['totals']['current_asset']);$this->assertSame('9000.00',$r['presentation']['totals']['noncurrent_liability']);$this->assertSame('1260.00',$r['presentation']['totals']['current_liability']);$this->assertNull(DB::table('accounting_operations')->find($id)->journal_id);
  $s=app(AccountingStatementExports::class);$xlsx=$s->xlsx($f->entity,$query,$f->maker);$file=tempnam(sys_get_temp_dir(),'synthetic-presentation');file_put_contents($file,$xlsx);$zip=new \ZipArchive;$this->assertTrue($zip->open($file)===true);$this->assertStringContainsString('Current and noncurrent',$zip->getFromName('xl/workbook.xml'));$this->assertStringContainsString('9000.00',$zip->getFromName('xl/worksheets/sheet4.xml'));$zip->close();unlink($file);
  $dir=storage_path('test-artifacts/statement-presentation');if(!is_dir($dir))mkdir($dir,0700,true);file_put_contents($dir.'/management-en.xlsx',$xlsx);foreach(['en','ar']as$lang){$pdf=$s->pdf($f->entity,$query,$f->maker,$lang);$this->assertStringStartsWith('%PDF-',$pdf);file_put_contents($dir.'/management-'.$lang.'.pdf',$pdf);}$this->assertSame($before,DB::table('accounting_journal_lines')->get()->toJson());
 }
 public function test_prospective_versions_do_not_reclassify_previous_periods_and_new_accounts_are_explicitly_unmapped():void {
  $f=new SalesLedgerFixture;$f->invoice($f->enroll());config(['accounting.operations_enabled'=>true,'accounting.lifecycle_enabled'=>true]);$first=$this->source($f,$this->data($f));$d=$this->data($f,['effective_on'=>'2026-12-11','supersedes_id'=>$first]);foreach($d['mappings']as&$m)if($m['account_id']===$f->accounts['2300'])$m['classification']='current_liability';unset($m);$second=$this->source($f,$d);$reports=app(AccountingReports::class);
  $this->assertSame($first,$reports->statements($f->entity,['from'=>'2026-12-08','to'=>'2026-12-10'],$f->maker)['presentation']['version_id']);$this->assertSame($second,$reports->statements($f->entity,['from'=>'2026-12-08','to'=>'2026-12-11'],$f->maker)['presentation']['version_id']);
  // A newly posted balance cannot silently inherit an invented category.
  $new=app(AccountingLedger::class)->configure($f->entity,'accounts',['code'=>'Z1101','name'=>'Synthetic new receivable presentation account','type'=>'asset','normal_balance'=>'debit','posting'=>true],$f->maker);
  $p=app(\App\Services\AccountingPresentation::class)->present($f->entity,'2026-12-11',['accounts'=>[['id'=>$new,'code'=>'Z1101','name'=>'Synthetic unmapped','type'=>'asset','closing'=>'1.00']]]);$this->assertSame('incomplete',$p['status']);$this->assertSame([$new],$p['unmapped']);
 }
 public function test_incomplete_or_misclassified_maps_and_maker_review_are_rejected():void {
  $f=new SalesLedgerFixture;config(['accounting.operations_enabled'=>true,'accounting.lifecycle_enabled'=>true]);$s=app(AccountingOperations::class);$d=$this->data($f);array_pop($d['mappings']);$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/operations/lifecycle/statement_policy',$this->header($f,$d))->assertUnprocessable();
  $d=$this->data($f);$d['mappings'][0]['classification']='current_liability';$this->postJson('/api/accounting/'.$f->entity.'/operations/lifecycle/statement_policy',$this->header($f,$d))->assertUnprocessable();
  $id=$s->prepare($f->entity,'lifecycle','statement_policy',$this->header($f,$this->data($f)),$f->maker);$this->postJson('/api/accounting/'.$f->entity.'/operations/'.$id.'/review',['decision'=>'approved','review_note'=>'Synthetic maker cannot approve own presentation'])->assertForbidden();
 }
}
