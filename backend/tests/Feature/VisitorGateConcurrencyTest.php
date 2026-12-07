<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\VisitorTickets;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\{DB,Crypt};
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;
class VisitorGateConcurrencyTest extends TestCase
{
    use DatabaseMigrations;
    protected function tearDown(): void
    {
        if(!$this->app?->environment('testing')||config('database.connections.mysql.host')!=='127.0.0.1'||DB::selectOne('SELECT DATABASE() AS n')->n!=='space_crm_test')throw new \RuntimeException('Refusing cleanup outside the isolated test database.');
        foreach(['visitor_ticket_audits','visitor_gate_scans','visitor_qr_tickets','visitor_ticket_policies','visitor_admission_reviews','visitor_admissions','visitor_identity_mappings','visitor_admission_inbox']as$t)DB::table($t)->delete();
        parent::tearDown();\Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated=false;
    }
    public function test_concurrent_gate_workers_with_different_request_ids_accept_only_one_first_entry(): void
    {
        config(['authorization.enabled'=>true,'intake.enabled'=>true,'visitor_tickets.enabled'=>true]);
        $admin=User::factory()->create(['role'=>'super_admin','status'=>'active']);$day=now('Africa/Cairo')->format('Y-m-d');
        $event=DB::table('exhibitions')->insertGetId(['name'=>'Synthetic gate concurrency','start_date'=>$day,'end_date'=>$day,'location'=>'Synthetic','currency'=>'EGP','status'=>'planning','created_by'=>$admin->id]);
        DB::table('registration_controls')->insert(['site'=>'green-life-expo','exhibition_id'=>$event,'type'=>'visitor','dates_approved'=>true,'visit_dates'=>json_encode([$day]),'timezone'=>'Africa/Cairo','updated_by'=>$admin->id]);
        DB::table('visitor_ticket_policies')->insert(['exhibition_id'=>$event,'enabled'=>true,'approved_by'=>$admin->id,'reason'=>'Synthetic concurrent admission policy','created_at'=>now(),'updated_at'=>now()]);
        $source=(string)Str::uuid();DB::table('intake_submissions')->insert(['source_id'=>$source,'source_system'=>'green-life-website','site'=>'green-life-expo','source_form'=>'visitor','type'=>'visitor','exhibition_id'=>$event,
            'original_payload'=>Crypt::encryptString('{}'),'source_hash'=>str_repeat('0',64),'name'=>'Synthetic visitor','email'=>'concurrent@example.test','country'=>'Egypt','language'=>'en','submitted_at'=>now()->subDay(),'status'=>'registered','visitor_registration_version'=>1,'visitor_visit_date'=>$day]);
        $ticket=app(VisitorTickets::class)->issue('green-life-expo',$event,$source);
        $server=stream_socket_server('tcp://127.0.0.1:0');$this->assertNotFalse($server);$barrier='tcp://'.stream_socket_get_name($server,false);$workers=[];$connections=[];
        $db=config('database.connections.mysql');$env=['APP_ENV'=>'testing','APP_KEY'=>config('app.key'),'DB_CONNECTION'=>'mysql','DB_URL'=>'','DB_HOST'=>'127.0.0.1','DB_PORT'=>(string)$db['port'],'DB_DATABASE'=>'space_crm_test','DB_USERNAME'=>$db['username'],'DB_PASSWORD'=>$db['password'],'CACHE_STORE'=>'array'];
        try{
            for($i=0;$i<2;$i++){$scan=['request_id'=>(string)Str::uuid(),'exhibition_id'=>$event,'credential'=>$ticket['credential'],'device_reference'=>'synthetic-gate-'.$i];
                $worker=new Process([PHP_BINARY,base_path('tests/Support/visitor-gate-worker.php')],base_path(),$env);$worker->setTimeout(45);$worker->setInput(json_encode(['barrier'=>$barrier,'exhibition_id'=>$event,'actor'=>$admin->id,'scan'=>$scan,
                    'proof'=>['source_id'=>$source,'site'=>'green-life-expo','exhibition_id'=>$event,'source_hash'=>str_repeat('0',64),'eligible'=>true,'visit_date'=>$day]],JSON_THROW_ON_ERROR));$worker->start();$workers[]=$worker;}
            foreach($workers as$worker){$c=stream_socket_accept($server,20);$this->assertNotFalse($c);stream_set_timeout($c,15);$this->assertSame("ready\n",fgets($c));$connections[]=$c;}
            foreach($connections as$c)fwrite($c,"go\n");$results=[];foreach($workers as$w){$w->wait();$this->assertSame(0,$w->getExitCode(),$w->getErrorOutput());$results[]=json_decode($w->getOutput(),true,32,JSON_THROW_ON_ERROR)['result'];}
            sort($results);$this->assertSame(['accepted','already_entered'],$results);$this->assertDatabaseCount('visitor_admissions',1);$this->assertSame(1,DB::table('visitor_gate_scans')->whereNotNull('entry_sequence')->count());
        }finally{foreach($connections as$c)fclose($c);fclose($server);foreach($workers as$w)if($w->isRunning())$w->stop();}
    }
}
