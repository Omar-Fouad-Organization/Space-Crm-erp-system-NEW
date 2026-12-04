<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\{DB,Crypt};
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class VisitorAttendanceConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function tearDown(): void
    {
        // Only guarded synthetic DB: immutable operational evidence must never be cleared this way.
        foreach (['visitor_admission_reviews','visitor_admissions','visitor_identity_mappings','visitor_admission_inbox'] as $table) { DB::table($table)->delete(); }
        parent::tearDown();
        \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated=false;
    }

    public function test_simultaneous_duplicate_bursts_create_one_effect_per_source_event(): void
    {
        $admin=User::factory()->create(['role'=>'super_admin','status'=>'active']);
        $day=now('Africa/Cairo')->format('Y-m-d');
        $event=DB::table('exhibitions')->insertGetId(['name'=>'Synthetic concurrency','start_date'=>$day,'end_date'=>$day,'location'=>'Synthetic','currency'=>'EGP','status'=>'planning','created_by'=>$admin->id]);
        DB::table('registration_controls')->insert(['site'=>'synthetic','exhibition_id'=>$event,'type'=>'visitor','dates_approved'=>true,'visit_dates'=>json_encode([$day]),'timezone'=>'Africa/Cairo','updated_by'=>$admin->id]);
        $uuid=(string)Str::uuid();
        DB::table('intake_submissions')->insert(['source_id'=>$uuid,'source_system'=>'green-life-website','site'=>'synthetic','source_form'=>'visitor','type'=>'visitor','exhibition_id'=>$event,'original_payload'=>Crypt::encryptString('{}'),'source_hash'=>str_repeat('0',64),'name'=>'Synthetic concurrency','email'=>'synthetic@example.test','country'=>'Egypt','language'=>'en','submitted_at'=>now()->subDay(),'status'=>'registered','visitor_registration_version'=>1,'visitor_visit_date'=>$day]);
        $events=[];
        for ($i=0;$i<10;$i++) { $events[]=['exhibition_id'=>$event,'site'=>'synthetic','source_id'=>$uuid,'external_identity'=>'synthetic-person','external_event_id'=>(string)Str::uuid(),'action'=>'entry','occurred_at'=>now()->utc()->toIso8601String(),'verification_method'=>'synthetic-receipt']; }
        $server=stream_socket_server('tcp://127.0.0.1:0'); $this->assertNotFalse($server);
        $barrier='tcp://'.stream_socket_get_name($server,false);
        $db=config('database.connections.mysql');
        $env=['APP_ENV'=>'testing','DB_CONNECTION'=>'mysql','DB_URL'=>'','DB_HOST'=>'127.0.0.1','DB_PORT'=>(string)$db['port'],'DB_DATABASE'=>'space_crm_test','DB_USERNAME'=>$db['username'],'DB_PASSWORD'=>$db['password'],'CACHE_STORE'=>'array'];
        $workers=[]; $connections=[];
        try {
            for ($i=0;$i<2;$i++) {
                $worker=new Process([PHP_BINARY,base_path('tests/Support/visitor-attendance-worker.php')],base_path(),$env);
                $worker->setInput(json_encode(compact('barrier','events'),JSON_THROW_ON_ERROR));$worker->setTimeout(45);$worker->start();$workers[]=$worker;
            }
            foreach ($workers as $worker) { $c=stream_socket_accept($server,20);$this->assertNotFalse($c);stream_set_timeout($c,10);$this->assertSame("ready\n",fgets($c));$connections[]=$c; }
            foreach ($connections as $c) { fwrite($c,"go\n"); }
            $results=[];
            foreach ($workers as $worker) { $worker->wait();$this->assertSame(0,$worker->getExitCode(),$worker->getErrorOutput());$results[]=json_decode($worker->getOutput(),true,flags:JSON_THROW_ON_ERROR); }
            $this->assertDatabaseCount('visitor_admission_inbox',10);$this->assertDatabaseCount('visitor_admissions',10);$this->assertDatabaseCount('visitor_identity_mappings',1);
            $this->assertSame(1,DB::table('visitor_admissions')->distinct()->count('submission_id'));
            if (!is_dir(storage_path('logs'))) { mkdir(storage_path('logs'),0755,true); }
            file_put_contents(storage_path('logs/visitor-attendance-concurrency.json'),json_encode(['synthetic'=>true,'workers'=>2,'deliveries'=>20,'accepted_events'=>10,'unique_visitors'=>1,'workers_measured'=>$results],JSON_PRETTY_PRINT));
        } finally {
            foreach ($connections as $c) { fclose($c); } fclose($server);
            foreach ($workers as $worker) { if ($worker->isRunning()) { $worker->stop(); } }
        }
    }
}
