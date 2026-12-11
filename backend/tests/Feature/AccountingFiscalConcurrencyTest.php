<?php
namespace Tests\Feature;
use App\Services\AccountingFiscalWorkflow;
use Illuminate\Support\Facades\{DB,Http,Queue};
use Symfony\Component\Process\Process;
use Tests\TestCase;
class AccountingFiscalConcurrencyTest extends TestCase {
 use \Tests\Support\IsolatedAccountingMigrations,\Tests\Support\FiscalWorkflowFixture;
 private function readyIntent():array {
  [$f,$invoice,$profile,$input,$cert,$key]=$this->fixture();$w=app(AccountingFiscalWorkflow::class);$id=$w->prepare($f->entity,$input,$f->maker);$this->sign($f,$id,$cert,$key);$this->transport();Queue::fake();$w->queue($f->entity,$id,$f->maker);return [$f,$id];
 }
 private function race($f,int $id,array $commands,bool $ordered=false):array {
  $server=stream_socket_server('tcp://127.0.0.1:0');$this->assertNotFalse($server);$db=config('database.connections.mysql');
  $env=['APP_ENV'=>'testing','APP_KEY'=>config('app.key'),'DB_CONNECTION'=>'mysql','DB_URL'=>'','DB_HOST'=>'127.0.0.1','DB_PORT'=>(string)$db['port'],'DB_DATABASE'=>'space_crm_test','DB_USERNAME'=>$db['username'],'DB_PASSWORD'=>$db['password'],'CACHE_STORE'=>'array'];
  $workers=[];$connections=[];$out=[];
  try{
   foreach($commands as $index=>$command){$p=new Process([PHP_BINARY,base_path('tests/Support/fiscal-delivery-worker.php')],base_path(),$env);$p->setInput(json_encode([...$command,'entity'=>$f->entity,'intent'=>$id,'internal'=>DB::table('accounting_fiscal_intents')->find($id)->internal_id,'ca'=>config('accounting_eta.signing_ca'),'index'=>$index,'barrier'=>'tcp://'.stream_socket_get_name($server,false)],JSON_THROW_ON_ERROR));$p->setTimeout(45);$p->start();$workers[]=$p;}
   foreach($workers as $p){$c=stream_socket_accept($server,20);$this->assertNotFalse($c);stream_set_timeout($c,10);$ready=trim(fgets($c));$this->assertMatchesRegularExpression('/^ready:[01]$/D',$ready);$index=(int)substr($ready,6);$this->assertArrayNotHasKey($index,$connections);$connections[$index]=$c;}
   ksort($connections);foreach($connections as $index=>$c){fwrite($c,"go\n");if($ordered)$workers[$index]->wait();}
   foreach($workers as $p){$p->wait();$this->assertSame(0,$p->getExitCode(),$p->getErrorOutput().$p->getOutput());$out[]=trim($p->getOutput());}return $out;
  }finally{foreach($connections as $c)fclose($c);fclose($server);foreach($workers as $p)if($p->isRunning())$p->stop();}
 }
 public function test_parallel_delivery_commits_one_fence_and_submits_once_without_gl_effect():void {
  [$f,$id]=$this->readyIntent();$before=DB::table('accounting_journal_lines')->orderBy('id')->get()->toJson();$command=['action'=>'deliver','actor'=>$f->maker->id];$this->assertSame(['handled','handled'],$this->race($f,$id,[$command,$command]));
  $this->assertSame(1,DB::table('accounting_fiscal_events')->where('intent_id',$id)->where('state','sending')->count());$this->assertSame(1,DB::table('accounting_audit_events')->where('action','fiscal.synthetic_test_transport')->count());$this->assertSame('submitted',DB::table('accounting_fiscal_events')->where('intent_id',$id)->orderByDesc('id')->value('state'));$this->assertSame($before,DB::table('accounting_journal_lines')->orderBy('id')->get()->toJson());Http::assertNothingSent();
 }
 public function test_preexisting_snapshot_cannot_requeue_an_independently_withdrawn_intent():void {
  [$f,$id]=$this->readyIntent();$this->assertSame(['withdrawn','blocked'],$this->race($f,$id,[['action'=>'withdraw','actor'=>$f->reviewer->id],['action'=>'queue','actor'=>$f->maker->id]],true));$this->assertSame('withdrawn',DB::table('accounting_fiscal_events')->where('intent_id',$id)->orderByDesc('id')->value('state'));$this->assertSame(0,DB::table('accounting_fiscal_events')->where('state','sending')->count());
 }
 public function test_outer_transaction_cannot_defer_the_submission_fence_commit():void {
  [$f,$id]=$this->readyIntent();DB::beginTransaction();try{app(AccountingFiscalWorkflow::class)->deliver($id,$f->maker->id);$this->fail('Delivery entered an uncommitted caller transaction');}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){$this->assertSame(409,$e->getStatusCode());}finally{DB::rollBack();}Http::assertNothingSent();$this->assertSame(0,DB::table('accounting_fiscal_events')->where('state','sending')->count());
 }
 public function test_preexisting_snapshot_cannot_use_a_replaced_finance_owner_approval():void {
  [$f,$id]=$this->readyIntent();$this->assertSame(['owner_changed','blocked'],$this->race($f,$id,[['action'=>'owner_change','actor'=>$f->maker->id,'new_owner'=>$f->maker->id],['action'=>'queue','actor'=>$f->maker->id]],true));$this->assertSame(1,DB::table('accounting_fiscal_events')->where('state','queued')->count());$this->assertSame(0,DB::table('accounting_fiscal_events')->where('state','sending')->count());
 }
}
