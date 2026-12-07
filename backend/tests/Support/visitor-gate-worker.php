<?php
require __DIR__.'/../../vendor/autoload.php';$app=require __DIR__.'/../../bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$input=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);$db=Illuminate\Support\Facades\DB::class;
if(!$app->environment('testing')||$db::selectOne('SELECT DATABASE() AS n')->n!=='space_crm_test'||config('database.connections.mysql.host')!=='127.0.0.1')throw new RuntimeException('Isolated worker only');
config(['authorization.enabled'=>true,'intake.enabled'=>true,'visitor_attendance.enabled'=>true,'visitor_tickets.enabled'=>true,'visitor_tickets.gate_enabled'=>true,'intake.key'=>str_repeat('k',40),'intake.exhibition_id'=>$input['exhibition_id'],'intake.peer_url'=>'http://127.0.0.1:19999']);
Illuminate\Support\Facades\Http::fake(['*'=>Illuminate\Support\Facades\Http::response($input['proof'])]);
$barrier=stream_socket_client($input['barrier']);fwrite($barrier,"ready\n");stream_set_timeout($barrier,20);if(trim(fgets($barrier))!=='go')throw new RuntimeException('Barrier unavailable');
$result=app(App\Services\VisitorGate::class)->scan($input['scan'],App\Models\User::findOrFail($input['actor']));fclose($barrier);echo json_encode($result,JSON_THROW_ON_ERROR);
