<?php

namespace Tests\Feature;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\ReadinessTestProcess;
use Tests\TestCase;

/** Real Website -> durable outbox -> signed ERP HTTP integration; no QR provider assumed. */
class FirstPartyVisitorHttpTest extends TestCase
{
    use DatabaseMigrations;
    private array $servers=[];
    private ?string $sourceId=null;

    protected function tearDown(): void
    {
        if(!$this->app?->environment('testing')||config('database.connections.mysql.host')!=='127.0.0.1'||DB::selectOne('SELECT DATABASE() AS n')->n!=='space_crm_test')throw new \RuntimeException('Refusing cleanup outside the isolated test database.');
        foreach (array_reverse($this->servers) as $server) { $server->stop(0); }
        if ($this->sourceId && config('database.connections.visitor_website')) {
            $web=DB::connection('visitor_website');
            if($web->selectOne('SELECT DATABASE() AS n')->n!=='green_life_expo_test')throw new \RuntimeException('Refusing companion cleanup outside the isolated test database.');
            $messages=$web->table('submission_outbox')->where('submission_id',$this->sourceId)->pluck('id');
            $web->table('submission_delivery_audits')->whereIn('message_id',$messages)->delete();
            $web->table('submission_outbox')->where('submission_id',$this->sourceId)->delete();
            $web->table('public_submissions')->where('id',$this->sourceId)->delete();
            DB::disconnect('visitor_website');
        }
        foreach(['visitor_ticket_audits','visitor_gate_scans','visitor_qr_tickets','visitor_ticket_policies','visitor_admission_reviews','visitor_admissions','visitor_identity_mappings','visitor_admission_inbox']as$t)DB::table($t)->delete();
        parent::tearDown();
        \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated=false;
    }

    private function port(): int
    {
        $socket=stream_socket_server('tcp://127.0.0.1:0');$this->assertNotFalse($socket);
        $port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);return $port;
    }
    private function server(string $directory,array $env,int $port): void
    {
        $p=new ReadinessTestProcess([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',$directory.'/public',$directory.'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'],$directory.'/public',$env);
        $this->servers[]=$p;$deadline=microtime(true)+15;
        do { $s=@stream_socket_client('tcp://127.0.0.1:'.$port,$code,$message,0.2);if($s){fclose($s);return;}usleep(50000); } while ($p->isRunning()&&microtime(true)<$deadline);
        $this->fail('Isolated visitor HTTP server failed to start.');
    }
    private function request(Client $client,string $method,string $path,array $options=[],int $expected=200): array
    {
        $r=$client->request($method,$path,['http_errors'=>false,'timeout'=>15]+$options);
        $body=(string)$r->getBody();$this->assertSame($expected,$r->getStatusCode(),$method.' '.$path.' '.substr($body,0,500));
        return json_decode($body,true)??[];
    }

    public function test_real_first_party_registration_ticket_gate_and_pending_withdrawal_use_signed_http(): void
    {
        $website=getenv('P13_WEBSITE_BACKEND')?:dirname(base_path()).'/web';
        $this->assertFileExists($website.'/artisan');
        $parsed=\Dotenv\Dotenv::parse(file_get_contents($website.'/.env.testing'));
        $this->assertNotSame(config('app.key'),$parsed['APP_KEY']);
        $db=config('database.connections.mysql');
        $webdb=array_replace($db,['database'=>'green_life_expo_test','username'=>$parsed['DB_USERNAME']??$db['username'],'password'=>$parsed['DB_PASSWORD']??$db['password']]);
        config(['database.connections.visitor_website'=>$webdb]);$web=DB::connection('visitor_website');
        $this->assertSame('green_life_expo_test',$web->selectOne('SELECT DATABASE() AS name')->name);
        $admin=User::factory()->create(['role'=>'super_admin','status'=>'active','password'=>Hash::make('SyntheticVisitor!2026')]);
        DB::table('settings')->insert(['id'=>1,'company_name'=>'SYNTHETIC visitor test','currency'=>'EGP','created_at'=>now(),'updated_at'=>now()]);
        $day=now('Africa/Cairo')->format('Y-m-d');
        $event=DB::table('exhibitions')->insertGetId(['name'=>'Synthetic paired visitor','start_date'=>$day,'end_date'=>$day,'location'=>'Synthetic','currency'=>'EGP','status'=>'planning','created_by'=>$admin->id]);
        DB::table('registration_controls')->insert(['site'=>'green-life-expo','exhibition_id'=>$event,'type'=>'visitor','enabled'=>true,'dates_approved'=>true,'visit_dates'=>json_encode([$day]),'timezone'=>'Africa/Cairo','policy_version'=>'synthetic-v1','privacy_notice_en'=>'Synthetic test consent','privacy_notice_ar'=>'موافقة تجريبية','updated_by'=>$admin->id]);
        DB::table('visitor_ticket_policies')->insert(['exhibition_id'=>$event,'enabled'=>true,'delivery_enabled'=>false,'allow_reentry'=>false,'approved_by'=>$admin->id,'reason'=>'Synthetic first-party ticket event approval','created_at'=>now(),'updated_at'=>now()]);
        $erpPort=$this->port();$webPort=$this->port();
        $common=['APP_ENV'=>'testing','APP_DEBUG'=>'false','DB_CONNECTION'=>'mysql','DB_URL'=>'','DB_HOST'=>'127.0.0.1','DB_PORT'=>(string)$db['port'],
            'CACHE_STORE'=>'array','SESSION_DRIVER'=>'file','SESSION_SECURE_COOKIE'=>'false','MAIL_MAILER'=>'array','QUEUE_CONNECTION'=>'sync','BCRYPT_ROUNDS'=>'4',
            'INTAKE_ENABLED'=>'true','INTAKE_EXHIBITION_ID'=>(string)$event,'INTAKE_SERVICE_KEY'=>str_repeat('s',40),'VISITOR_QR_CHECKIN_ENABLED'=>'true','VISITOR_TICKETS_ENABLED'=>'true','VISITOR_FIRST_PARTY_GATE_ENABLED'=>'true','VISITOR_TICKET_DELIVERY_ENABLED'=>'false','GRANULAR_AUTHORIZATION_ENABLED'=>'true'];
        $erpEnv=$common+['APP_KEY'=>config('app.key'),'APP_URL'=>'http://127.0.0.1:'.$erpPort,'DB_DATABASE'=>'space_crm_test','DB_USERNAME'=>$db['username'],'DB_PASSWORD'=>$db['password'],'INTAKE_PEER_URL'=>'http://127.0.0.1:'.$webPort];
        $webEnv=$common+['APP_KEY'=>$parsed['APP_KEY'],'APP_URL'=>'http://127.0.0.1:'.$webPort,'DB_DATABASE'=>'green_life_expo_test','DB_USERNAME'=>$webdb['username'],'DB_PASSWORD'=>$webdb['password'],'INTAKE_PEER_URL'=>'http://127.0.0.1:'.$erpPort];
        $migrate=new Process([PHP_BINARY,'artisan','migrate','--force','--no-interaction'],$website,$webEnv);$migrate->setTimeout(90);$this->assertSame(0,$migrate->run());
        $this->server(base_path(),$erpEnv,$erpPort);$this->server($website,$webEnv,$webPort);
        $public=new Client(['base_uri'=>'http://127.0.0.1:'.$webPort,'cookies'=>new CookieJar(),'headers'=>['Accept'=>'application/json']]);
        $staff=new Client(['base_uri'=>'http://127.0.0.1:'.$erpPort,'cookies'=>new CookieJar(),'headers'=>['Accept'=>'application/json']]);
        $control=$this->request($public,'GET','/api/registrations/controls');$this->assertTrue($control['data']['controls']['visitor']['open']);
        $publicCsrf=$this->request($public,'GET','/api/auth/csrf')['token'];
        $public=new Client(['base_uri'=>'http://127.0.0.1:'.$webPort,'cookies'=>$public->getConfig('cookies'),'headers'=>['Accept'=>'application/json','X-CSRF-TOKEN'=>$publicCsrf]]);
        $payload=['name'=>'زائر تجريبي Synthetic visitor','email'=>'visitor-'.Str::uuid().'@example.test','country'=>'Egypt','country_code'=>'+20','phone'=>'1000000000','language'=>'ar','interests'=>['organic'],'visit_date'=>$day,'operational_consent'=>true,'marketing_consent'=>false,'policy_version'=>'synthetic-v1'];
        $input=['idempotency_key'=>(string)Str::uuid(),'type'=>'visitor','payload'=>$payload,'website_url'=>'','started_at'=>time()-5];
        $accepted=$this->request($public,'POST','/api/registrations/submit',['json'=>$input],201)['data'];$this->sourceId=$accepted['id'];
        $this->assertSame('registered',$accepted['status']);$this->assertStringContainsString('No email or QR ticket',$accepted['message']);
        $this->assertSame('pending',$web->table('submission_outbox')->where('submission_id',$this->sourceId)->value('status'));
        $this->assertDatabaseCount('visitor_admissions',0);
        $worker=new Process([PHP_BINARY,'artisan','intake:deliver','--limit=1'],$website,$webEnv);$worker->setTimeout(30);$this->assertSame(0,$worker->run());
        $this->assertSame('delivered',$web->table('submission_outbox')->where('submission_id',$this->sourceId)->value('status'));
        $this->assertDatabaseHas('intake_submissions',['source_id'=>$this->sourceId,'exhibition_id'=>$event,'status'=>'registered','visitor_visit_date'=>$day]);
        $this->request($public,'POST','/api/registrations/submit',['json'=>$input]);
        $this->assertSame(1,DB::table('intake_submissions')->where('source_id',$this->sourceId)->count());
        $csrf=$this->request($staff,'GET','/api/session')['csrf_token'];
        $this->request($staff,'POST','/api/login',['headers'=>['X-CSRF-TOKEN'=>$csrf],'json'=>['email'=>$admin->email,'password'=>'SyntheticVisitor!2026']]);
        $report=$this->request($staff,'GET','/api/intake/attendance?exhibition_id='.$event);
        $this->assertTrue($report['available']);$this->assertSame(0,$report['metrics']['verified_visitors']);$this->assertSame(1,$report['metrics']['registered']);
        $expoMetrics = fn() => $this->request($staff,'GET','/api/records/exhibitions?ids='.$event)['data'][0]['visitor_metrics'];
        $this->assertSame(['registered'=>1,'recorded_check_ins'=>0,'recorded_entry_events'=>0],$expoMetrics());
        $ticketResponse=$this->request($public,'POST','/api/registrations/ticket',['json'=>['id'=>$this->sourceId,'token'=>$accepted['receipt_token']]]);
        $this->assertArrayNotHasKey('credential',$ticketResponse['data']);$this->assertStringContainsString('<svg',$ticketResponse['data']['qr_svg']);
        $this->assertDatabaseCount('visitor_admissions',0);
        $credential=\Illuminate\Support\Facades\Crypt::decryptString(DB::table('visitor_qr_tickets')->value('encrypted_token'));
        $staffToken=$this->request($staff,'GET','/api/session')['csrf_token'];
        $browserTools=storage_path('stage5-browser-tools.json');
        if (is_file($browserTools)) {
            $tools=json_decode(file_get_contents($browserTools),true,flags:JSON_THROW_ON_ERROR);
            $browser=new Process([$tools['node'],base_path('tests/Support/visitor-ticket-browser.cjs')],base_path());
            $browser->setInput(json_encode(['tools'=>$tools,'erp'=>'http://127.0.0.1:'.$erpPort,'email'=>$admin->email,'password'=>'SyntheticVisitor!2026','event'=>$event,'website'=>'http://127.0.0.1:'.$webPort,'receipt_id'=>$this->sourceId,'receipt_token'=>$accepted['receipt_token']],JSON_THROW_ON_ERROR));
            $browser->setTimeout(90);$this->assertSame(0,$browser->run(),$browser->getErrorOutput());$this->assertSame('PASS',json_decode($browser->getOutput(),true)['status']);
        }
        $first=DB::table('visitor_admissions')->exists()?'already_entered':'accepted';
        $scan=['request_id'=>(string)Str::uuid(),'exhibition_id'=>$event,'credential'=>$credential,'device_reference'=>'synthetic-http-gate'];
        $entered=$this->request($staff,'POST','/api/intake/gate/scan',['headers'=>['X-CSRF-TOKEN'=>$staffToken],'json'=>$scan]);$this->assertSame($first,$entered['result']);
        $scan['request_id']=(string)Str::uuid();$duplicate=$this->request($staff,'POST','/api/intake/gate/scan',['headers'=>['X-CSRF-TOKEN'=>$staffToken],'json'=>$scan]);$this->assertSame('already_entered',$duplicate['result']);
        $report=$this->request($staff,'GET','/api/intake/attendance?exhibition_id='.$event);$this->assertSame(1,$report['metrics']['verified_visitors']);$this->assertSame(1,$report['metrics']['entry_events']);
        $this->assertSame(['registered'=>1,'recorded_check_ins'=>1,'recorded_entry_events'=>1],$expoMetrics());
        $this->request($public,'POST','/api/registrations/withdraw',['json'=>['id'=>$this->sourceId,'token'=>$accepted['receipt_token']]]);
        // The public withdrawal has NOT reached the ERP outbox receiver yet.
        $this->assertDatabaseHas('intake_submissions',['source_id'=>$this->sourceId,'status'=>'registered']);$scan['request_id']=(string)Str::uuid();
        $denied=$this->request($staff,'POST','/api/intake/gate/scan',['headers'=>['X-CSRF-TOKEN'=>$staffToken],'json'=>$scan]);$this->assertSame('source_registration_ineligible',$denied['result']);
        $worker=new Process([PHP_BINARY,'artisan','intake:deliver','--limit=1'],$website,$webEnv);$worker->setTimeout(30);$this->assertSame(0,$worker->run());
        $this->assertDatabaseHas('intake_submissions',['source_id'=>$this->sourceId,'status'=>'withdrawn']);$this->assertDatabaseCount('visitor_admissions',1);
        $this->assertSame(['registered'=>0,'recorded_check_ins'=>1,'recorded_entry_events'=>1],$expoMetrics());
    }
}
