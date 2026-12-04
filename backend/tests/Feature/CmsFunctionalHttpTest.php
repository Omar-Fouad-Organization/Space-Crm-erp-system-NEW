<?php

namespace Tests\Feature;

use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\{DB, Hash};
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\ReadinessTestProcess;
use Tests\TestCase;

/** Actual paired CMS HTTP, sessions, signatures, storage and public readback; synthetic databases only. */
class CmsFunctionalHttpTest extends TestCase
{
    use DatabaseMigrations;
    private array $servers = [];
    private array $created = [];
    private array $originalIds = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->servers) as $server) { $server->stop(0); }
        if (config('database.connections.cms_website')) {
            $web = DB::connection('cms_website');
            foreach ($this->originalIds as $table=>$ids) { $web->table($table)->whereNotIn('id',$ids)->delete(); }
            DB::disconnect('cms_website');
        }
        parent::tearDown();
        \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
    }

    private function port(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0'); $this->assertNotFalse($socket);
        $port = (int) substr(strrchr(stream_socket_get_name($socket,false),':'),1); fclose($socket); return $port;
    }
    private function server(string $directory, array $environment, int $port): void
    {
        $router = $directory.'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
        $process = new ReadinessTestProcess([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',$directory.'/public',$router],$directory.'/public',$environment);
        $this->servers[] = $process; $deadline = microtime(true)+15;
        do { $s = @stream_socket_client('tcp://127.0.0.1:'.$port,$code,$message,0.2); if ($s) { fclose($s); return; } usleep(50000); } while ($process->isRunning() && microtime(true)<$deadline);
        $this->fail('Synthetic CMS server failed to start.');
    }
    private function requestJson(Client $client, string $method, string $path, array $options=[], int $expected=200): array
    {
        $response = $client->request($method,$path,['http_errors'=>false,'timeout'=>15]+$options);
        $body = (string) $response->getBody();
        $this->assertSame($expected,$response->getStatusCode(),$method.' '.$path.' '.substr($body,0,500));
        return json_decode($body,true,flags:JSON_THROW_ON_ERROR);
    }

    public function test_actual_cms_upload_versioned_save_public_readback_and_editor_acceptance(): void
    {
        $website = getenv('P13_WEBSITE_BACKEND') ?: dirname(base_path()).'/web'; $this->assertFileExists($website.'/artisan');
        $parsed = \Dotenv\Dotenv::parse(file_get_contents($website.'/.env.testing'));
        $db = config('database.connections.mysql');
        $webdb = array_replace($db,['database'=>'green_life_expo_test','username'=>$parsed['DB_USERNAME']??$db['username'],'password'=>$parsed['DB_PASSWORD']??$db['password']]);
        config(['database.connections.cms_website'=>$webdb]); $web = DB::connection('cms_website');
        $this->assertSame('green_life_expo_test',$web->selectOne('SELECT DATABASE() AS n')->n);
        $this->assertNotSame(config('app.key'),$parsed['APP_KEY']);
        $password = 'SyntheticCmsAcceptance!2026';
        $admin = User::factory()->create(['role'=>'super_admin','status'=>'active','password'=>Hash::make($password)]);
        $event = DB::table('exhibitions')->insertGetId(['name'=>'SYNTHETIC CMS event','start_date'=>'2027-01-01','end_date'=>'2027-01-03','location'=>'Synthetic','currency'=>'EGP','status'=>'planning','created_by'=>$admin->id]);
        DB::table('settings')->insert(['id'=>1,'company_name'=>'SYNTHETIC CMS','currency'=>'EGP']);
        $erpPort = $this->port(); $webPort = $this->port(); $origin = 'http://127.0.0.1:'.$webPort;
        $common = ['APP_ENV'=>'testing','APP_DEBUG'=>'false','DB_CONNECTION'=>'mysql','DB_URL'=>'','DB_HOST'=>'127.0.0.1','DB_PORT'=>(string)$db['port'],'CACHE_STORE'=>'array','SESSION_DRIVER'=>'file','SESSION_SECURE_COOKIE'=>'false','MAIL_MAILER'=>'array','QUEUE_CONNECTION'=>'sync','BCRYPT_ROUNDS'=>'4','CMS_GATEWAY_ENABLED'=>'true','CMS_GATEWAY_KEY'=>str_repeat('c',48),'CMS_ERP_EXHIBITION_ID'=>(string)$event,'CMS_PUBLIC_BINDINGS_ENABLED'=>'true'];
        $erpEnv = $common+['APP_KEY'=>config('app.key'),'APP_URL'=>'http://127.0.0.1:'.$erpPort,'DB_DATABASE'=>'space_crm_test','DB_USERNAME'=>$db['username'],'DB_PASSWORD'=>$db['password'],'SESSION_COOKIE'=>'space_cms_erp_test','GRANULAR_AUTHORIZATION_ENABLED'=>'true','GREEN_LIFE_PUBLIC_ORIGIN'=>$origin,'GREEN_LIFE_CMS_GATEWAY_URL'=>$origin.'/api/internal/cms'];
        $webEnv = $common+['APP_KEY'=>$parsed['APP_KEY'],'APP_URL'=>$origin,'DB_DATABASE'=>'green_life_expo_test','DB_USERNAME'=>$webdb['username'],'DB_PASSWORD'=>$webdb['password'],'SESSION_COOKIE'=>'greenlife_cms_web_test'];
        $migrate = new Process([PHP_BINARY,'artisan','migrate','--force','--no-interaction'],$website,$webEnv); $migrate->setTimeout(90); $this->assertSame(0,$migrate->run());
        foreach (['site_settings','page_content','photos','packages','faqs','translations','blogs','partners','cms_gateway_audits'] as $table) { $this->originalIds[$table]=$web->table($table)->pluck('id')->all(); }
        foreach ([['logo_url','/images/green_life_expo_logo_variations_20251225134629_1.webp','branding'],['favicon_url','/favicon.ico','branding'],['meta_title','SYNTHETIC saved SEO title','seo'],['color_primary','130  45% 30%','colors'],['site_language','en','general']] as [$key,$value,$category]) {
            $id = (string)Str::uuid(); $this->created['site_settings'][]=$id;
            $web->table('site_settings')->insert(['id'=>$id,'setting_key'=>$key,'setting_value'=>$value,'category'=>$category,'setting_type'=>'text']);
        }
        $storage = $website.'/storage/app/public'; if (!is_dir($storage)) { mkdir($storage,0755,true); }
        $this->server(base_path(),$erpEnv,$erpPort); $this->server($website,$webEnv,$webPort);
        $staff = new Client(['base_uri'=>'http://127.0.0.1:'.$erpPort,'cookies'=>new CookieJar(),'headers'=>['Accept'=>'application/json']]);
        $token = $this->requestJson($staff,'GET','/api/session')['csrf_token'];
        $token = $this->requestJson($staff,'POST','/api/login',['headers'=>['X-CSRF-TOKEN'=>$token],'json'=>['email'=>$admin->email,'password'=>$password]])['csrf_token'];
        $base = '/api/website-cms/green-life-expo';
        $query = ['operation'=>'list','filters'=>[['column'=>'setting_key','operator'=>'eq','value'=>'logo_url']],'expected_version'=>null];
        $before = $this->requestJson($staff,'POST',$base.'/resources/branding',['headers'=>['X-CSRF-TOKEN'=>$token],'json'=>$query])['data'][0];
        $image = imagecreatetruecolor(400,100); imagealphablending($image,false); imagesavealpha($image,true); imagefill($image,0,0,imagecolorallocatealpha($image,0,0,0,127)); imagefilledrectangle($image,5,10,395,90,imagecolorallocatealpha($image,20,130,90,0)); ob_start(); imagepng($image); $png=ob_get_clean(); ob_start(); imagewebp($image); $webp=ob_get_clean(); imagedestroy($image);
        $uploaded = $this->requestJson($staff,'POST',$base.'/uploads',['headers'=>['X-CSRF-TOKEN'=>$token],'multipart'=>[['name'=>'bucket','contents'=>'premium_logos'],['name'=>'file','contents'=>$png,'filename'=>'synthetic-logo.png','headers'=>['Content-Type'=>'image/png']]]]);
        $url = $uploaded['data']['url']; $this->assertMatchesRegularExpression('#^/storage/premium_logos/[a-f0-9-]+\.png$#',$url);
        $this->assertSame($png,file_get_contents($website.'/storage/app/public/'.substr($url,9)));
        $public = new Client(['base_uri'=>$origin,'headers'=>['Accept'=>'application/json']]);
        $this->assertSame(200,$public->get($url)->getStatusCode());
        $command = ['operation'=>'upsert','records'=>['setting_key'=>'logo_url','setting_value'=>$origin.$url,'category'=>'branding','setting_type'=>'image'],'expected_version'=>$before['_version']];
        $saved = $this->requestJson($staff,'POST',$base.'/resources/branding',['headers'=>['X-CSRF-TOKEN'=>$token],'json'=>$command])['data'][0];
        $this->assertSame($origin.$url,$saved['setting_value']);
        $this->assertSame($saved['setting_value'],$web->table('site_settings')->where('setting_key','logo_url')->value('setting_value'));
        $read = $this->requestJson($staff,'POST',$base.'/resources/branding',['headers'=>['X-CSRF-TOKEN'=>$token],'json'=>$query])['data'][0]; $this->assertSame($saved['_version'],$read['_version']);
        $this->requestJson($staff,'POST',$base.'/resources/branding',['headers'=>['X-CSRF-TOKEN'=>$token],'json'=>$command],409);
        $publicValue = $this->requestJson($public,'GET','/api/resources/site_settings?'.http_build_query(['filters'=>json_encode([['column'=>'setting_key','operator'=>'eq','value'=>'logo_url']])]))['data'][0]['setting_value']; $this->assertSame($saved['setting_value'],$publicValue);
        $roles = [
            'reader'=>['website.view','branding.view','content.view'],
            'content'=>['website.view','content.view','content.create','content.edit','content.publish'],
            'branding'=>['website.view','branding.view','branding.edit','branding.publish'],
            'uploader'=>['website.view','branding.view','media.view','media.upload'],
            'unprivileged'=>[],
        ];
        $accounts = [];
        foreach ($roles as $role=>$permissions) {
            $user = User::factory()->create(['role'=>'support','status'=>'active','authorization_scoped'=>true,'record_scope'=>'all','password'=>Hash::make($password)]);
            DB::table('exhibition_user')->insert(['user_id'=>$user->id,'exhibition_id'=>$event,'granted_by'=>$admin->id]);
            foreach ($permissions as $permission) { DB::table('user_permission_overrides')->insert(['user_id'=>$user->id,'permission'=>$permission,'allowed'=>true,'granted_by'=>$admin->id]); }
            $actor = new Client(['base_uri'=>'http://127.0.0.1:'.$erpPort,'cookies'=>new CookieJar(),'headers'=>['Accept'=>'application/json']]);
            $csrf = $this->requestJson($actor,'GET','/api/session')['csrf_token'];
            $csrf = $this->requestJson($actor,'POST','/api/login',['headers'=>['X-CSRF-TOKEN'=>$csrf],'json'=>['email'=>$user->email,'password'=>$password]])['csrf_token'];
            $headers = ['X-CSRF-TOKEN'=>$csrf];
            $this->requestJson($actor,'POST',$base.'/resources/branding',['headers'=>$headers,'json'=>$query],in_array('branding.view',$permissions,true)?200:403);
            $this->requestJson($actor,'POST',$base.'/uploads',['headers'=>$headers,'multipart'=>[['name'=>'bucket','contents'=>'premium_logos'],['name'=>'file','contents'=>$png,'filename'=>'synthetic-role.png','headers'=>['Content-Type'=>'image/png']]]],$role==='uploader'?200:403);
            $this->requestJson($actor,'POST',$base.'/resources/branding',['headers'=>$headers,'json'=>['operation'=>'update','filters'=>[['column'=>'id','operator'=>'eq','value'=>$saved['id']]],'records'=>['setting_value'=>$saved['setting_value']],'expected_version'=>$saved['_version']]],$role==='branding'?200:403);
            if ($role==='content') {
                $this->requestJson($actor,'POST',$base.'/resources/content',['headers'=>$headers,'json'=>['operation'=>'create','records'=>['page_name'=>'synthetic','section_name'=>'permission','content_key'=>'content-editor-proof','content_value'=>'SYNTHETIC authorized content','content_type'=>'text'],'expected_version'=>null]]);
            }
            $accounts[$role] = ['email'=>$user->email,'password'=>$password];
        }
        $toolsFile = storage_path('cms-test-tools.json');
        if (is_file($toolsFile)) {
            $tools = json_decode(file_get_contents($toolsFile),true,flags:JSON_THROW_ON_ERROR);
            $browser = new Process([$tools['node'],base_path('tests/Support/cms-functional-browser.cjs')],base_path());
            $browser->setInput(json_encode(['tools'=>$tools,'erp'=>'http://127.0.0.1:'.$erpPort,'website'=>$origin,'email'=>$admin->email,'password'=>$password,'png'=>base64_encode($png),'webp'=>base64_encode($webp),'accounts'=>$accounts],JSON_THROW_ON_ERROR));
            $browser->setTimeout(240); $this->assertSame(0,$browser->run(),$browser->getErrorOutput()); $this->assertSame('PASS',json_decode($browser->getOutput(),true)['status']);
        }
        foreach (['clients','deals','payments','invoices','commissions','booths','b2b_meetings','visitor_admissions'] as $table) { $this->assertDatabaseCount($table,0); }
    }
}
