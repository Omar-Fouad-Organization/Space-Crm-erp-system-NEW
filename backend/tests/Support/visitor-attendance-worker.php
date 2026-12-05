<?php

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('testing') || config('database.connections.mysql.database') !== 'space_crm_test'
    || config('database.connections.mysql.host') !== '127.0.0.1'
    || Illuminate\Support\Facades\DB::selectOne('SELECT DATABASE() AS name')->name !== 'space_crm_test') { exit(2); }
$input = json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
config(['authorization.enabled'=>true,'intake.enabled'=>true,'visitor_attendance.enabled'=>true]);
$app->instance(App\Services\VisitorAdmissionSource::class,new Tests\Support\SyntheticVisitorAdmissionSource);
$barrier = stream_socket_client($input['barrier'],$code,$message,10);
if (!$barrier) { exit(3); }
fwrite($barrier,"ready\n");
if (trim(fgets($barrier)) !== 'go') { exit(4); }
fclose($barrier);
$start = microtime(true);
try {
    foreach ($input['events'] as $event) {
        $body = json_encode($event,JSON_THROW_ON_ERROR);
        $service = app(App\Services\VisitorAttendance::class);
        $id = $service->receive($body,['proof'=>hash_hmac('sha256',$body,'synthetic-test-key')]);
        $service->process($id);
    }
    echo json_encode(['events'=>count($input['events']),'seconds'=>microtime(true)-$start]);
} catch (Throwable $e) { fwrite(STDERR,'Synthetic admission worker failed: '.get_class($e)); exit(5); }
