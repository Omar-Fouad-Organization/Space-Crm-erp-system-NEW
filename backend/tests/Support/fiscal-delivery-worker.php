<?php
require __DIR__.'/../../vendor/autoload.php';
$app=require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\{DB,Http,Queue};
use App\Services\AccountingFiscalWorkflow;
if(!app()->environment('testing')||config('database.connections.mysql.host')!=='127.0.0.1'||config('database.connections.mysql.database')!=='space_crm_test'||!empty(config('database.connections.mysql.url'))||DB::selectOne('SELECT DATABASE() n')->n!=='space_crm_test')throw new RuntimeException('Dedicated synthetic database required');
$m=json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR);
config(['authorization.enabled'=>true,'accounting.enabled'=>true,'accounting.posting_enabled'=>true,'accounting.sales_posting_enabled'=>true,'accounting_eta.workflow_enabled'=>true,'accounting_eta.signing_ca'=>$m['ca'],'accounting_eta.environment'=>'preproduction','accounting_eta.invoice'=>['enabled'=>true,'issuer_verified'=>true,'client_id'=>'synthetic-concurrency','client_secret'=>'synthetic-only']]);
Http::preventStrayRequests();Queue::fake();
Http::fake(function($r)use($m){
 if(str_contains($r->url(),'/connect/token'))return Http::response(['access_token'=>'synthetic-only','token_type'=>'Bearer','expires_in'=>3600]);
 if(!str_contains($r->url(),'/documentsubmissions/'))throw new RuntimeException('Unexpected synthetic endpoint');
 DB::table('accounting_audit_events')->insert(['entity_id'=>$m['entity'],'actor_id'=>$m['actor'],'action'=>'fiscal.synthetic_test_transport','record_id'=>$m['intent'],'payload'=>'{"synthetic_only":true}','created_at'=>now()]);
 usleep(250000);
 return Http::response(['submissionUUID'=>'SYNTH-CONCURRENT-ACK','acceptedDocuments'=>[['internalId'=>$m['internal'],'uuid'=>'SYNTH-CONCURRENT-DOCUMENT']],'rejectedDocuments'=>[]],202);
});
if($m['action']!=='deliver'){DB::beginTransaction();DB::table('accounting_fiscal_events')->get();DB::table('accounting_fiscal_profiles')->get();DB::table('accounting_entities')->get();}
$socket=stream_socket_client($m['barrier'],$errno,$error,15);if(!$socket)throw new RuntimeException('Synthetic barrier unavailable');stream_set_timeout($socket,20);fwrite($socket,'ready:'.$m['index']."\n");if(fgets($socket)!=="go\n")throw new RuntimeException('Synthetic barrier not released');
try{
 $w=app(AccountingFiscalWorkflow::class);$actor=\App\Models\User::findOrFail($m['actor']);
 if($m['action']==='deliver'){$w->deliver($m['intent'],$m['actor']);echo 'handled';}
 elseif($m['action']==='withdraw'){$w->withdraw($m['entity'],$m['intent'],['reason'=>'Synthetic independent owner withdraws before external attempt'],$actor);DB::commit();echo 'withdrawn';}
 elseif($m['action']==='queue'){$w->queue($m['entity'],$m['intent'],$actor);DB::commit();echo 'queued';}
 elseif($m['action']==='owner_change'){DB::table('accounting_entities')->where('id',$m['entity'])->lockForUpdate()->firstOrFail();DB::table('accounting_entities')->where('id',$m['entity'])->update(['finance_owner_id'=>$m['new_owner']]);DB::commit();echo 'owner_changed';}
 else throw new RuntimeException('Unsupported synthetic action');
}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){if(DB::transactionLevel())DB::rollBack();if(!in_array($e->getStatusCode(),[403,409],true))throw $e;echo 'blocked';}
finally{fclose($socket);}
