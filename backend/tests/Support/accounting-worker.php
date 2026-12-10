<?php

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use App\Services\AccountingLedger;

if (!app()->environment('testing') || config('database.connections.mysql.database') !== 'space_crm_test'
    || config('database.connections.mysql.host') !== '127.0.0.1' || !empty(config('database.connections.mysql.url'))
    || DB::selectOne('SELECT DATABASE() AS name')->name !== 'space_crm_test') {
    throw new RuntimeException('Disposable loopback accounting database required.');
}
config(['authorization.enabled' => true, 'accounting.enabled' => true, 'accounting.posting_enabled' => true]);
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$actor = \App\Models\User::findOrFail($input['actor']);
DB::beginTransaction();
DB::table('accounting_journals')->get();
DB::table('accounting_entity_memberships')->get();
DB::table('accounting_policy_versions')->get();
DB::table('accounting_tax_code_versions')->get();
$barrier = stream_socket_client($input['barrier'], $errno, $message, 15);
if (!$barrier) { throw new RuntimeException('Accounting test barrier unavailable.'); }
stream_set_timeout($barrier, 20); fwrite($barrier, 'ready:'.$input['worker_index']."\n");
if (fgets($barrier) !== "go\n") { throw new RuntimeException('Accounting barrier did not release.'); }
try {
    if ($input['action']==='bank_allocate') {config(['accounting.bank_reconciliation_enabled'=>true]);app(\App\Services\AccountingBankAllocations::class)->allocate($input['entity'],$input['statement'],$input['payload'],$actor);DB::commit();echo 'allocated';
    } elseif (in_array($input['action'], ['approve_policy', 'approve_tax'], true)) {
        $kind = $input['action'] === 'approve_policy' ? 'policy' : 'tax';
        app(\App\Services\AccountingGovernance::class)->approve($input['entity'], $input['version_id'], $kind, $actor);
        DB::commit(); echo 'version_approved';
    } elseif ($input['action'] === 'revoke') {
        app(AccountingLedger::class)->membership($input['entity'], ['user_id' => $input['target'], 'access' => false, 'reason' => 'Synthetic concurrent entity access revocation'], $actor);
        DB::commit(); echo 'revoked';
    } elseif ($input['action'] === 'close') {
        app(AccountingLedger::class)->periodLock($input['entity'], $input['period'], ['status' => 'closed', 'reason' => 'Synthetic concurrent posting lock'], $actor);
        DB::commit(); echo 'closed';
    } else {
        app(AccountingLedger::class)->transition($input['entity'], $input['journal'], 'post', $actor);
        DB::commit(); echo 'posted';
    }
} catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
    if (DB::transactionLevel()) { DB::rollBack(); }
    if (!in_array($e->getStatusCode(), [404, 422], true)) { throw $e; }
    echo 'blocked';
} catch (Throwable $e) {
    if (DB::transactionLevel()) { DB::rollBack(); }
    throw $e;
} finally { fclose($barrier); }
