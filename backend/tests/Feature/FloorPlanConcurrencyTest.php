<?php
namespace Tests\Feature;
use Tests\Support\IsolatedAccountingMigrations;
use Tests\Support\SalesLedgerFixture;
use Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
class FloorPlanConcurrencyTest extends TestCase {
 use IsolatedAccountingMigrations;
 public function test_simultaneous_first_saves_have_one_winner_and_preserve_booth_inventory():void {
  $f=new SalesLedgerFixture;$booth=DB::table('booths')->first();$before=DB::table('booths')->get()->toJson();$server=stream_socket_server('tcp://127.0.0.1:0');$this->assertNotFalse($server);$address='tcp://'.stream_socket_get_name($server,false);$db=config('database.connections.mysql');$env=['APP_ENV'=>'testing','APP_KEY'=>config('app.key'),'DB_CONNECTION'=>'mysql','DB_URL'=>'','DB_HOST'=>'127.0.0.1','DB_PORT'=>(string)$db['port'],'DB_DATABASE'=>'space_crm_test','DB_USERNAME'=>$db['username'],'DB_PASSWORD'=>$db['password'],'CACHE_STORE'=>'array','GRANULAR_AUTHORIZATION_ENABLED'=>'true'];$workers=[];$connections=[];
  try{foreach([20,200]as$x){$drawing=['exhibition_id'=>$booth->exhibition_id,'hall'=>$booth->hall??'','expected_version'=>0,'placements'=>[['booth_id'=>$booth->id,'x'=>$x,'y'=>20,'width'=>100,'height'=>60]]];$p=new Process([PHP_BINARY,base_path('tests/Support/save-floorplan.php')],base_path(),$env);$p->setInput(json_encode(['barrier'=>$address,'user'=>$f->maker->id,'drawing'=>$drawing]));$p->setTimeout(40);$p->start();$workers[]=$p;}foreach($workers as$p){$s=stream_socket_accept($server,20);$this->assertNotFalse($s);stream_set_timeout($s,15);$this->assertSame("ready\n",fgets($s));$connections[]=$s;}foreach($connections as$s)fwrite($s,"go\n");$results=[];foreach($workers as$p){$p->wait();$this->assertSame(0,$p->getExitCode(),$p->getErrorOutput());$results[]=trim($p->getOutput());}sort($results);$this->assertSame(['saved','stale'],$results);$this->assertDatabaseCount('floor_plans',1);$this->assertDatabaseHas('floor_plans',['revision'=>1]);$this->assertDatabaseCount('booth_layouts',1);$this->assertSame($before,DB::table('booths')->get()->toJson());}finally{foreach($connections as$s)fclose($s);fclose($server);foreach($workers as$p)if($p->isRunning())$p->stop();}
 }
}
