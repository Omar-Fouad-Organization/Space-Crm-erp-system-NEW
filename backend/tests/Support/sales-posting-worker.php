<?php

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

if (!app()->environment('testing') || config('database.connections.mysql.host') !== '127.0.0.1' || !empty(config('database.connections.mysql.url'))
    || DB::selectOne('SELECT DATABASE() AS n')->n !== 'space_crm_test') { throw new RuntimeException('Disposable loopback database required.'); }
config(['authorization.enabled' => true, 'accounting.enabled' => true, 'accounting.posting_enabled' => true, 'accounting.sales_posting_enabled' => true, 'accounting.sales_adjustments_enabled' => true,'accounting.fx_enabled'=>true,'accounting.source_amendments_enabled'=>true,'accounting.chargebacks_enabled'=>true,'accounting.cutover_review_enabled'=>true,'accounting.historical_opening_enabled'=>true,'accounting.customer_opening_enabled'=>true,'accounting.joint_opening_enabled'=>true,'accounting.historical_commissions_enabled'=>true,'commission_ledger.enabled'=>true,'commission_ledger.payouts_enabled'=>true]);
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
config(['accounting.bank_reconciliation_enabled'=>true,'accounting.recognition_enabled'=>true]);
config(['accounting.historical_adjustments_enabled'=>true]);
config(['accounting.historical_amendments_enabled'=>true]);
config(['accounting.debit_notes_enabled'=>true,'accounting.operations_enabled'=>true,'accounting.payroll_enabled'=>true,'accounting.payroll_adjustments_enabled'=>true]);
config(['accounting.post_invoice_prices_enabled'=>true,'accounting.prospective_policies_enabled'=>true]);
$actor = \App\Models\User::findOrFail($input['actor']);
DB::beginTransaction();
foreach (['accounting_sales_enrollments', 'accounting_sales_clearings', 'accounting_sales_allocations', 'accounting_journals'] as $table) { DB::table($table)->get(); }
$barrier = stream_socket_client($input['barrier'], $errno, $message, 15); if (!$barrier) { throw new RuntimeException('Barrier unavailable.'); }
stream_set_timeout($barrier, 20); fwrite($barrier, 'ready:'.$input['worker_index']."\n");
if (fgets($barrier) !== "go\n") { throw new RuntimeException('Worker not released.'); }
try {
    if(isset($input['delay_us']))usleep(min(1000000,max(0,(int)$input['delay_us'])));
    if($input['action']==='recognition_review'){app(\App\Services\AccountingOperations::class)->review($input['entity'],$input['source'],['decision'=>'approved','review_note'=>'Synthetic concurrent independent recognition owner review'],$actor);$result='approved';}elseif($input['action']==='bank_match'){app(\App\Services\AccountingBankReconciliation::class)->match($input['entity'],$input['source'],$input['payload'],$actor);$result='matched';}elseif($input['action']==='bank_review'){app(\App\Services\AccountingBankReconciliation::class)->review($input['entity'],$input['source'],['decision'=>'approved','review_note'=>'Synthetic concurrent independent bank reconciliation review'],$actor);$result='approved';}elseif($input['action']==='payroll_prepare'){app(\App\Services\AccountingOperations::class)->prepare($input['entity'],'payroll',$input['kind'],$input['payload'],$actor);$result='prepared';}elseif($input['action']==='native_commission_request'){app(\App\Services\CommissionOperations::class)->request($input['payload'],$actor);$result='prepared';}elseif($input['action']==='payroll_review'){app(\App\Services\AccountingOperations::class)->review($input['entity'],$input['source'],['decision'=>'approved','review_note'=>'Synthetic concurrent independent payroll owner review'],$actor);$result='approved';}elseif($input['action']==='purchase_review'){config(['accounting.operations_enabled'=>true]);app(\App\Services\AccountingOperations::class)->review($input['entity'],$input['source'],['decision'=>'approved','review_note'=>'Synthetic concurrent supplier owner review'],$actor);$result='approved';} elseif ($input['action']==='future_policy_review') {
        app(\App\Services\AccountingProspectivePolicies::class)->review($input['entity'],$input['source'],['decision'=>'approved','review_note'=>'Synthetic competing independent future policy reviews'],$actor);$result='applied';
    } elseif ($input['action']==='pricing_review') {
        app(\App\Services\AccountingPostInvoicePrices::class)->review($input['entity'],$input['source'],['decision'=>'approved','review_note'=>'Synthetic competing independent original invoice price reviews'],$actor);$result='approved';
    } elseif ($input['action']==='joint_new_receipt') {
        app(\App\Services\CrmService::class)->save('payments',$input['payload'],$actor);$result='recorded';
    } elseif ($input['action']==='commission_new_payout') {
        $service=app(\App\Services\CommissionOperations::class);$r=$service->request($input['payload'],\App\Models\User::findOrFail($input['requester']));$service->review($r['id'],['decision'=>'approved','review_note'=>'Synthetic independently reviewed payout racing cutover'],$actor);$result='approved';
    } elseif ($input['action']==='commission_review') {
        app(\App\Services\CommissionOperations::class)->review($input['source'],['decision'=>'approved','review_note'=>'Synthetic concurrent independent bank payout verification'],$actor);$result='approved';
    } elseif ($input['action']==='commission_booking') {
        app(\App\Services\AccountingHistoricalCommissions::class)->prepare($input['entity'],$input['payload'],$actor);$result='prepared';
    } elseif ($input['action']==='fx_approve') {
        app(\App\Services\AccountingFx::class)->approve($input['entity'],$input['source'],$actor);$result='approved';
    } elseif ($input['action']==='fx_void') {
        app(\App\Services\AccountingFx::class)->approveVoid($input['entity'],$input['source'],$actor);$result='approved';
    } elseif ($input['action']==='amendment') {
        app(\App\Services\AccountingSourceAmendments::class)->approveAmendment($input['entity'],$input['source'],$actor);$result='approved';
    } elseif ($input['action'] === 'post') {
        app(\App\Services\AccountingLedger::class)->transition($input['entity'], $input['source'], 'post', $actor); $result = 'posted';
    } else {
        app(\App\Services\AccountingSalesPosting::class)->approve($input['entity'], $input['action'], $input['source'], $actor); $result = 'approved';
    }
    DB::commit(); echo $result;
} catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
    if (DB::transactionLevel()) { DB::rollBack(); }
    if (!in_array($e->getStatusCode(), [404, 409, 422], true)) { throw $e; }
    echo 'blocked';
} finally { fclose($barrier); }
