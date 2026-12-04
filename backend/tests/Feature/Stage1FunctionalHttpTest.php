<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CrmService;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\{DB, Hash};
use Symfony\Component\Process\Process;
use Tests\Support\{B2BFixture, ReadinessTestProcess};
use Tests\TestCase;

class Stage1FunctionalHttpTest extends TestCase
{
    use DatabaseMigrations;
    private ?ReadinessTestProcess $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop(0);
        parent::tearDown();
        \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
    }

    public function test_real_employee_sessions_and_optional_original_ui_invoice_readiness_cycle(): void
    {
        $f=B2BFixture::create();$password='SyntheticStage1!2026';$f['user']->forceFill(['password'=>Hash::make($password)])->save();
        DB::table('settings')->insert(['id'=>1,'company_name'=>'SYNTHETIC Stage 1','currency'=>'EGP']);
        $deal=DB::table('deals')->where('exhibition_id',$f['event'])->orderBy('id')->first();$crm=app(CrmService::class);
        $schedule=$crm->save('payment_schedules',['name'=>'SYNTHETIC schedule','deal_id'=>$deal->id,'amount'=>'1000','due_date'=>'2027-01-01'],$f['user']);
        $crm->save('payments',['name'=>'SYNTHETIC partial receipt','payment_schedule_id'=>$schedule['id'],'amount'=>'200.50','paid_date'=>'2027-01-01','method'=>'cash'],$f['user']);
        $reader=User::factory()->create(['role'=>'support','status'=>'active','authorization_scoped'=>true,'record_scope'=>'all','password'=>Hash::make($password)]);
        DB::table('exhibition_user')->insert(['user_id'=>$reader->id,'exhibition_id'=>$f['event'],'granted_by'=>$f['user']->id]);
        foreach(['invoices.view','financial.fields.view','deals.view','exhibitions.view','clients.view']as$p)DB::table('user_permission_overrides')->insert(['user_id'=>$reader->id,'permission'=>$p,'allowed'=>true,'granted_by'=>$f['user']->id]);
        $socket=stream_socket_server('tcp://127.0.0.1:0');$this->assertNotFalse($socket);$port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);$origin='http://127.0.0.1:'.$port;$db=config('database.connections.mysql');
        $environment=['APP_ENV'=>'testing','APP_DEBUG'=>'false','APP_KEY'=>config('app.key'),'APP_URL'=>$origin,'DB_CONNECTION'=>'mysql','DB_HOST'=>'127.0.0.1','DB_PORT'=>(string)$db['port'],'DB_DATABASE'=>'space_crm_test','DB_USERNAME'=>$db['username'],'DB_PASSWORD'=>$db['password'],'DB_URL'=>'','SESSION_DRIVER'=>'file','SESSION_SECURE_COOKIE'=>'false','SESSION_COOKIE'=>'space_stage1_synthetic','CACHE_STORE'=>'array','QUEUE_CONNECTION'=>'sync','MAIL_MAILER'=>'array','BCRYPT_ROUNDS'=>'4','GRANULAR_AUTHORIZATION_ENABLED'=>'true','B2B_ENABLED'=>'true','EXHIBITOR_READINESS_ENABLED'=>'true','READINESS_DOCUMENTS_ENABLED'=>'false','B2B_ONSITE_ENABLED'=>'false'];
        $this->server=new ReadinessTestProcess([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',base_path('public'),base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],base_path('public'),$environment);
        $ready=false;for($i=0;$i<100;$i++){$s=@stream_socket_client('tcp://127.0.0.1:'.$port,$code,$message,0.1);if($s){fclose($s);$ready=true;break;}usleep(50000);}$this->assertTrue($ready);
        $client=new Client(['base_uri'=>$origin,'cookies'=>new CookieJar(),'http_errors'=>false,'timeout'=>15,'headers'=>['Accept'=>'application/json']]);
        $token=json_decode((string)$client->get('/api/session')->getBody(),true)['csrf_token'];
        $login=$client->post('/api/login',['headers'=>['X-CSRF-TOKEN'=>$token],'json'=>['email'=>$reader->email,'password'=>$password]]);$this->assertSame(200,$login->getStatusCode());$token=json_decode((string)$login->getBody(),true)['csrf_token'];
        $this->assertSame(200,$client->get('/api/records/invoices')->getStatusCode());
        $this->assertSame(403,$client->post('/api/records/invoices',['headers'=>['X-CSRF-TOKEN'=>$token],'json'=>['name'=>'SYNTHETIC denied','deal_id'=>$deal->id,'due_date'=>'2027-01-01']])->getStatusCode());
        $this->assertSame(403,$client->get('/api/b2b/readiness/'.$f['event'])->getStatusCode());
        $this->assertSame(200,$client->post('/api/logout',['headers'=>['X-CSRF-TOKEN'=>$token],'json'=>[]])->getStatusCode());
        $toolsFile=storage_path('stage1-test-tools.json');
        if(is_file($toolsFile)){
            $tools=json_decode(file_get_contents($toolsFile),true,flags:JSON_THROW_ON_ERROR);
            $process=new Process([$tools['node'],base_path('tests/Support/stage1-browser.cjs')],base_path());$process->setTimeout(240);
            $process->setInput(json_encode(['tools'=>$tools,'origin'=>$origin,'owner'=>['email'=>$f['user']->email,'password'=>$password],'reader'=>['email'=>$reader->email,'password'=>$password],'event'=>$f['event'],'deal'=>$deal->id],JSON_THROW_ON_ERROR));
            $this->assertSame(0,$process->run(),$process->getErrorOutput());$this->assertSame('PASS',json_decode($process->getOutput(),true)['status']);
            $this->assertDatabaseCount('invoices',1);$this->assertDatabaseCount('readiness_requirements',1);$this->assertDatabaseCount('readiness_results',1);$this->assertDatabaseCount('readiness_handovers',0);
        }
        $this->assertSame(2,DB::table('deals')->where('exhibition_id',$f['event'])->count());$this->assertSame(1,DB::table('payments')->count());
    }
}
