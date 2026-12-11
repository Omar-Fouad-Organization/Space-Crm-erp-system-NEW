<?php
namespace Tests\Feature;
use App\Services\{AccountingEvidence,AccountingEvidenceScanner};
use App\Jobs\ScanAccountingEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Queue,Storage};
use Illuminate\Support\Str;
use Tests\Support\PurchasingFixture;
use Tests\TestCase;
class AccountingEvidenceTest extends TestCase {
 use RefreshDatabase;
 private function fixture():array {
  Queue::fake();Storage::fake('local');$f=new PurchasingFixture;$order=$f->order('2','25');config(['accounting_scanning.enabled'=>true,'accounting_scanning.scanner_verified'=>true,'accounting_scanning.host'=>'scanner.test','accounting_scanning.port'=>3310]);
  return [$f,$order];
 }
 private function pdf(string $tail=''):UploadedFile{return UploadedFile::fake()->createWithContent('synthetic.pdf',"%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n".$tail."\n%%EOF\n");}
 private function input():array{return ['command_key'=>(string)Str::uuid(),'file'=>$this->pdf(),'label'=>'Synthetic private supplier proof','reason'=>'Synthetic original supplier attachment, never a real operational file'];}
 private function engine(string $status):void {$this->app->instance(AccountingEvidenceScanner::class,new class($status)extends AccountingEvidenceScanner {public function __construct(private string $result){}public function assertConfigured():void{}public function scan(#[\SensitiveParameter]string $bytes):array{return ['status'=>$this->result,'reference'=>'isolated-test-only'];}});}
 public function test_quarantine_scan_independent_review_replacement_and_immutable_history_do_not_change_books():void {
  [$f,$order]=$this->fixture();$s=app(AccountingEvidence::class);$before=DB::table('accounting_journals')->get()->toJson();$input=$this->input();$id=$s->upload($f->entity,$order,$input,$f->maker);$this->assertSame($id,$s->upload($f->entity,$order,$input,$f->maker));$this->assertSame(1,DB::table('accounting_evidence')->count());
  $this->actingAs($f->maker)->get('/api/accounting/'.$f->entity.'/evidence/'.$id.'/download')->assertStatus(423);
  $this->engine('clean');$this->assertSame('clean',$s->scan($id));$this->assertSame('clean',$s->scan($id));$this->assertSame(1,DB::table('accounting_evidence_scans')->count());
  $this->postJson('/api/accounting/'.$f->entity.'/evidence/'.$id.'/review',['decision'=>'approved','note'=>'Synthetic uploader must not review own evidence'])->assertForbidden();
  $review=['decision'=>'changes_requested','note'=>'Synthetic reviewer requests a replacement original attachment'];$s->review($f->entity,$id,$review,$f->reviewer);$s->review($f->entity,$id,$review,$f->reviewer);$replacement=$s->upload($f->entity,$order,[...$this->input(),'supersedes_id'=>$id],$f->maker);$s->scan($replacement);$s->review($f->entity,$replacement,['decision'=>'approved','note'=>'Synthetic independent owner verifies replacement evidence'],$f->reviewer);
  $this->assertStringStartsWith('%PDF-',$s->download($f->entity,$replacement,$f->maker)['bytes']);$this->assertCount(2,$s->overview($f->entity,$order,$f->maker)['records']);$this->assertSame(2,DB::table('accounting_evidence_reviews')->count());$this->assertSame($before,DB::table('accounting_journals')->get()->toJson());
  try{DB::table('accounting_evidence')->where('id',$id)->delete();$this->fail('Retained history must not delete');}catch(\Illuminate\Database\QueryException $e){$this->assertStringContainsString('Financial evidence history is immutable',$e->getMessage());}
 }
 public function test_unavailable_infected_tampered_and_wrong_permission_remain_private_and_unapprovable():void {
  [$f,$order]=$this->fixture();$s=app(AccountingEvidence::class);$id=$s->upload($f->entity,$order,$this->input(),$f->maker);$this->engine('unavailable');$this->assertSame('unavailable',$s->scan($id));$this->actingAs($f->reviewer)->postJson('/api/accounting/'.$f->entity.'/evidence/'.$id.'/review',['decision'=>'approved','note'=>'Synthetic no clean result must fail closed'])->assertUnprocessable();
  $this->engine('infected');$this->assertSame('infected',$s->scan($id));$this->get('/api/accounting/'.$f->entity.'/evidence/'.$id.'/download')->assertStatus(423);
  $other=$s->upload($f->entity,$order,$this->input(),$f->maker);$row=DB::table('accounting_evidence')->find($other);Storage::disk('local')->put($row->path,'Synthetic changed bytes');$this->assertSame('tampered',$s->scan($other));
  $actor=\App\Models\User::factory()->create(['role'=>'finance','status'=>'active','record_scope'=>'all','all_exhibitions'=>true]);app(\App\Services\AccountingLedger::class)->membership($f->entity,['user_id'=>$actor->id,'access'=>true,'reason'=>'Synthetic evidence reader without attachment access'],$f->reviewer);DB::table('user_permission_overrides')->insert(['user_id'=>$actor->id,'permission'=>'accounting.evidence_view','allowed'=>false,'granted_by'=>$f->reviewer->id,'created_at'=>now(),'updated_at'=>now()]);$actor->increment('auth_version');$actor->refresh();$this->actingAs($actor)->getJson('/api/accounting/'.$f->entity.'/operations/'.$order.'/evidence')->assertForbidden();$this->get('/api/accounting/'.$f->entity.'/evidence/'.$id.'/download')->assertForbidden();$this->assertSame(0,DB::table('accounting_evidence_reviews')->count());
 }
 public function test_pdf_size_command_replay_source_scope_and_default_scanner_gate_are_enforced():void {
  [$f,$order]=$this->fixture();$s=app(AccountingEvidence::class);$input=$this->input();$id=$s->upload($f->entity,$order,$input,$f->maker);
  $this->actingAs($f->maker)->post('/api/accounting/'.$f->entity.'/operations/'.$order.'/evidence',[...$input,'label'=>'Synthetic changed replay'],['Accept'=>'application/json'])->assertConflict();
  $this->post('/api/accounting/'.$f->entity.'/operations/'.$order.'/evidence',[...$this->input(),'file'=>UploadedFile::fake()->createWithContent('bad.pdf','not a PDF')],['Accept'=>'application/json'])->assertUnprocessable();
  $this->post('/api/accounting/'.$f->entity.'/operations/'.$order.'/evidence',[...$this->input(),'file'=>$this->pdf(str_repeat('x',2097152))],['Accept'=>'application/json'])->assertUnprocessable();
  $this->get('/api/accounting/'.($f->entity+1000).'/evidence/'.$id.'/download')->assertNotFound();
  config(['accounting_scanning.scanner_verified'=>false]);$this->post('/api/accounting/'.$f->entity.'/operations/'.$order.'/evidence',$this->input(),['Accept'=>'application/json'])->assertStatus(503);
  Queue::assertPushed(ScanAccountingEvidence::class,fn($job)=>$job->evidenceId===$id);Queue::assertPushed(ScanAccountingEvidence::class,1);
 }
}
