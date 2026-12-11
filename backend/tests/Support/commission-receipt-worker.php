<?php

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use App\Services\{CommissionLedger, CrmService};

if (!app()->environment('testing') || config('database.connections.mysql.database') !== 'space_crm_test'
    || config('database.connections.mysql.host') !== '127.0.0.1' || DB::selectOne('SELECT DATABASE() AS name')->name !== 'space_crm_test') throw new RuntimeException('Disposable database required.');
config(['authorization.enabled' => true, 'commission_ledger.enabled' => true, 'commission_ledger.new_deals_enabled' => true]);
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$actor = \App\Models\User::findOrFail($input['actor']);
// Establish a stale repeatable-read snapshot before contending for the deal lock.
DB::beginTransaction();
DB::table('commission_ledger_entries')->get();
$barrier = stream_socket_client($input['barrier'], $errno, $message, 15);
if (!$barrier) throw new RuntimeException('Barrier unavailable.');
stream_set_timeout($barrier, 20); fwrite($barrier, "ready\n");
if (fgets($barrier) !== "go\n") throw new RuntimeException('Barrier did not release.');
try {
    if (isset($input['payment_id'])) {
        app(CommissionLedger::class)->receipt(DB::table('payments')->find($input['payment_id']), $actor->id);
    } else {
        app(CrmService::class)->save('payments', $input['receipt'], $actor);
    }
    DB::commit(); echo 'posted';
} catch (Throwable $e) { if (DB::transactionLevel()) DB::rollBack(); throw $e; }
finally { fclose($barrier); }
