<?php
// Isolated subprocess for committed metric geometry races; never called by a web route.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

if (!app()->environment('testing') || config('database.default') !== 'mysql'
    || config('database.connections.mysql.host') !== '127.0.0.1'
    || config('database.connections.mysql.database') !== 'space_crm_test'
    || !empty(config('database.connections.mysql.url'))) {
    fwrite(STDERR, 'Refusing metric worker outside isolated loopback schema.'); exit(2);
}
$identity = DB::selectOne('SELECT DATABASE() AS n, @@port AS p');
if ($identity->n !== 'space_crm_test' || (int) $identity->p !== (int) config('database.connections.mysql.port')) {
    fwrite(STDERR, 'Unexpected metric worker database identity.'); exit(2);
}
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
if (!preg_match('/^tcp:\/\/127\.0\.0\.1:[0-9]+$/D', $input['barrier'] ?? '')) exit(3);
if (isset($input['snapshot_booth_id'])) {
    // Reproduce an overlapping RR transaction, without adding test hooks to production code.
    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    DB::beginTransaction();
    DB::table('booths')->where('id', $input['snapshot_booth_id'])->first();
}
$socket = stream_socket_client($input['barrier'], $errorCode, $errorText, 15);
if (!$socket) exit(3);
stream_set_timeout($socket, 20);
fwrite($socket, 'ready:'.$input['worker_key']."\n");
if (trim((string) fgets($socket)) !== 'go') exit(4);
fclose($socket);

try {
    $actor = App\Models\User::findOrFail($input['user_id']);
    switch ($input['mode']) {
        case 'place':
            app(App\Services\MetricFloorPlans::class)->save($input['payload'], $actor);
            break;
        case 'hall':
            app(App\Services\MetricFloorPlans::class)->configure($input['payload'], $actor);
            break;
        case 'resize':
        case 'scope':
            app(App\Services\CrmService::class)->save('booths', $input['payload'], $actor, $input['booth_id']);
            break;
        default:
            throw new RuntimeException('Unknown metric race mode');
    }
    if (isset($input['snapshot_booth_id'])) DB::commit();
    echo json_encode(['status' => 'saved'], JSON_THROW_ON_ERROR);
} catch (Illuminate\Validation\ValidationException $e) {
    echo json_encode(['status' => 'invalid'], JSON_THROW_ON_ERROR);
} catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
    $status = [409 => 'stale', 422 => 'invalid', 404 => 'not_found'][$e->getStatusCode()] ?? null;
    if (!$status) { fwrite(STDERR, 'Unexpected metric worker HTTP status.'); exit(5); }
    echo json_encode(['status' => $status], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    // Never print connection details or private fixture payloads.
    fwrite(STDERR, 'Metric race worker failed: '.get_class($e)); exit(5);
} finally {
    while (DB::transactionLevel() > 0) DB::rollBack();
}
