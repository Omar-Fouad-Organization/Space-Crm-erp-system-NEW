<?php
namespace Tests\Feature;
use App\Services\{AccountingLedger,AccountingOperations};
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\HistoricalOperatingFixture;
use Tests\TestCase;
class AccountingHistoricalOperatingConcurrencyTest extends TestCase {
 use \Tests\Support\IsolatedAccountingMigrations;
 private function race($f,array $commands):array {
  $server=stream_socket_server('tcp://127.0.0.1:0');$this->assertNotFalse($server);$db=config('database.connections.mysql');$env=['APP_ENV'=>'testing','DB_CONNECTION'=>'mysql','DB_URL'=>'','DB_HOST'=>'127.0.0.1','DB_PORT'=>(string)$db['port'],'DB_DATABASE'=>'space_crm_test','DB_USERNAME'=>$db['username'],'DB_PASSWORD'=>$db['password'],'CACHE_STORE'=>'array'];$workers=[];$connections=[];$out=[];
  try{foreach($commands as$i=>$command){$p=new Process([PHP_BINARY,base_path('tests/Support/historical-operating-worker.php')],base_path(),$env);$p->setInput(json_encode([...$command,'entity'=>$f->entity,'index'=>$i,'barrier'=>'tcp://'.stream_socket_get_name($server,false)],JSON_THROW_ON_ERROR));$p->setTimeout(50);$p->start();$workers[]=$p;}foreach($workers as$p){$c=stream_socket_accept($server,20);$this->assertNotFalse($c);stream_set_timeout($c,10);$ready=trim(fgets($c));$this->assertMatchesRegularExpression('/^ready:[01]$/D',$ready);$i=(int)substr($ready,6);$this->assertArrayNotHasKey($i,$connections);$connections[$i]=$c;}foreach($connections as$c)fwrite($c,"go\n");foreach($workers as$p){$p->wait();$this->assertSame(0,$p->getExitCode(),$p->getErrorOutput().$p->getOutput());$out[]=trim($p->getOutput());}return $out;}
  finally{foreach($connections as$c)fclose($c);fclose($server);foreach($workers as$p)if($p->isRunning())$p->stop();}
 }
 public function test_competing_closings_and_post_replays_have_one_original_supplier_and_asset_authority():void {
  $f=new HistoricalOperatingFixture;$journals=[];foreach(['A','B']as$tag){$f->lines[5]['source_key']='ACTUAL-CLOSING-EQUITY-'.$tag;$a=$f->adopt(false);$j=$a['journal'];$l=app(AccountingLedger::class);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);$journals[]=$j;}$out=$this->race($f,array_map(fn($j)=>['action'=>'post','source'=>$j,'actor'=>$f->maker->id],$journals));sort($out);$this->assertSame(['blocked','posted'],$out);$this->assertDatabaseCount('accounting_historical_operating_adoptions',4);$this->assertDatabaseCount('accounting_historical_operating_entries',5);$this->assertDatabaseCount('accounting_outbox',1);$winner=DB::table('accounting_outbox')->value('journal_id');$cmd=['action'=>'post','source'=>$winner,'actor'=>$f->maker->id];$this->assertSame(['posted','posted'],$this->race($f,[$cmd,$cmd]));$this->assertDatabaseCount('accounting_outbox',1);
 }
 public function test_competing_supplier_settlements_reserve_the_original_remaining_payable_once():void {
  $f=new HistoricalOperatingFixture;$a=$f->adopt();$ids=[];foreach(['A','B']as$tag)$ids[]=$f->prepareSource('payment',['invoice_id'=>$a['invoice'],'amount'=>'50','execution_reference'=>'SYNTH-HISTORICAL-RACING-PAYMENT-'.$tag]);$out=$this->race($f,array_map(fn($id)=>['action'=>'review','source'=>$id,'actor'=>$f->reviewer->id],$ids));sort($out);$this->assertSame(['approved','blocked'],$out);$this->assertSame(1,DB::table('accounting_operations')->whereIn('id',$ids)->where('status','approved')->count());$this->assertSame(1000,app(\App\Services\AccountingPurchases::class)->invoiceAvailable($f->entity,DB::table('accounting_operations')->find($a['invoice'])));$this->assertDatabaseCount('accounting_outbox',1);
 }
}
