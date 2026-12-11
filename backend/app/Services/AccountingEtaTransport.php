<?php
namespace App\Services;
use Illuminate\Support\Facades\{Cache,Crypt,Http};

/** Official ETA transport only. Does not manufacture issuer data, signatures, UUIDs or GL effects. */
class AccountingEtaTransport
{
 private function endpoints():array {
  return match(config('accounting_eta.environment')){
   'preproduction'=>['https://id.preprod.eta.gov.eg','https://api.preprod.invoicing.eta.gov.eg'],
   'production'=>['https://id.eta.gov.eg','https://api.invoicing.eta.gov.eg'],
   default=>abort(503,'An approved ETA environment is required.'),
  };
 }
 public function readiness(string $channel):array {
  abort_unless(in_array($channel,['invoice','receipt'],true),422);$c=config('accounting_eta.'.$channel,[]);$missing=[];
  foreach($channel==='invoice'?['client_id','client_secret','issuer_verified']:['client_id','client_secret','serial','os_version','model','preshared_key','pos_verified']as$key)if(empty($c[$key]))$missing[]=$key;
  if(!in_array(config('accounting_eta.environment'),['preproduction','production'],true))$missing[]='approved_environment';
  return ['channel'=>$channel,'enabled'=>(bool)($c['enabled']??false),'ready'=>(bool)($c['enabled']??false)&&!$missing,'missing'=>$missing,'environment'=>config('accounting_eta.environment'),'basis'=>'Transport readiness only. Issuer applicability, original source mapping, active schemas, approved signatures and actual tax validation are separate prerequisites.'];
 }
 private function configured(string $channel):array {
  abort_unless($this->readiness($channel)['ready'],503,'ETA channel is disabled or required private configuration is missing.');$this->endpoints();return config('accounting_eta.'.$channel);
 }
 private function request() {
  return Http::acceptJson()->connectTimeout(5)->timeout(20)->withOptions(['verify'=>true,'allow_redirects'=>false,
   'on_headers'=>function($response){$n=$response->getHeaderLine('Content-Length');if($n!==''&&(!ctype_digit($n)||(int)$n>2097152))throw new \RuntimeException('ETA response limit exceeded.');},
   'progress'=>function($total,$downloaded){if($downloaded>2097152)throw new \RuntimeException('ETA response limit exceeded.');},
  ]);
 }
 private function tokenKey(string $channel,array $c):string{return 'accounting-eta:'.hash('sha256',json_encode([config('accounting_eta.environment'),$channel,$c]));}
 private function token(string $channel):string {
  $c=$this->configured($channel);$key=$this->tokenKey($channel,$c);
  return Cache::lock($key.':lock',30)->block(3,function()use($channel,$c,$key){
   if($encrypted=Cache::get($key))return Crypt::decryptString($encrypted);
   [$identity]=$this->endpoints();$request=$this->request()->asForm();$body=['grant_type'=>'client_credentials'];
   if($channel==='invoice')$request=$request->withBasicAuth($c['client_id'],$c['client_secret']);
   else{$request=$request->withHeaders(['posserial'=>$c['serial'],'pososversion'=>$c['os_version'],'posmodelframework'=>$c['model'],'presharedkey'=>$c['preshared_key']]);$body+=['client_id'=>$c['client_id'],'client_secret'=>$c['client_secret']];}
   try{$response=$request->post($identity.'/connect/token',$body);}catch(\Throwable){abort(503,'ETA authentication transport unavailable.');}
   abort_unless($response->status()===200,503,'ETA authentication rejected; verify approved account configuration.');
   $data=$response->json();abort_unless(is_array($data)&&is_string($data['access_token']??null)&&strlen($data['access_token'])>=8&&strlen($data['access_token'])<=16384&&strtolower($data['token_type']??'')==='bearer'&&is_int($data['expires_in']??null)&&$data['expires_in']>60&&$data['expires_in']<=86400,503,'ETA authentication response is unsupported.');
   Cache::put($key,Crypt::encryptString($data['access_token']),$data['expires_in']-60);return $data['access_token'];
  });
 }
 /** One request only. Callers must retain an immutable intent before invoking and reconcile unknown outcomes. */
 public function submit(string $channel,#[\SensitiveParameter]array $payload):array{return $this->submitPayload($channel,$payload);}
 public function submitJson(string $channel,#[\SensitiveParameter]string $json):array{app(AccountingEtaCanonical::class)->serialize($json);return $this->submitPayload($channel,json_decode($json,true,32,JSON_THROW_ON_ERROR),$json);}
 private function submitPayload(string $channel,#[\SensitiveParameter]array $payload,?string $raw=null):array {
  $c=$this->configured($channel);$key=$channel==='invoice'?'documents':'receipts';
  abort_unless(isset($payload[$key])&&is_array($payload[$key])&&array_is_list($payload[$key])&&count($payload[$key])>=1&&count($payload[$key])<=100&&strlen(json_encode($payload,JSON_THROW_ON_ERROR))<=1048576,422,'Use a bounded reviewed fiscal payload.');
  abort_if(array_diff(array_keys($payload),$channel==='invoice'?['documents']:['receipts','signatures']),422);
  if($channel==='receipt')abort_unless(!empty($payload['signatures'])&&is_array($payload['signatures']),422,'Approved receipt submission signatures are required.');
  foreach($payload[$key]as$document){abort_unless(is_array($document),422);if($channel==='invoice')abort_unless(is_string($document['internalId']??null)&&strlen($document['internalId'])<=100&&!empty($document['signatures'])&&is_array($document['signatures']),422,'Reviewed invoice identity and signatures are required.');}
  $token=$this->token($channel);[, $api]=$this->endpoints();$path=$channel==='invoice'?'/api/v1.0/documentsubmissions/':'/api/v1/receiptsubmissions';
  try{$response=($raw===null?$this->request()->withToken($token)->post($api.$path,$payload):$this->request()->withToken($token)->withBody($raw,'application/json')->send('POST',$api.$path));}catch(\Throwable){return ['outcome'=>'unknown','reason'=>'transport_interrupted','retry_submission'=>false];}
  if($response->status()===401){Cache::forget($this->tokenKey($channel,$c));return ['outcome'=>'authentication_rejected','retry_submission'=>false];}
  if($response->status()===429){$retry=$response->header('Retry-After');return ['outcome'=>'throttled','retry_after_seconds'=>is_string($retry)&&ctype_digit($retry)?min(86400,max(1,(int)$retry)):60,'retry_submission'=>false];}
  if($response->status()!==202)return ['outcome'=>in_array($response->status(),[400,403,413],true)?'rejected':'unknown','http_status'=>$response->status(),'retry_submission'=>false];
  $data=$response->json();if(!is_array($data)||!is_string($data['submissionUUID']??null)||!preg_match('/^[A-Za-z0-9-]{1,64}$/D',$data['submissionUUID']))return ['outcome'=>'unknown','reason'=>'unsupported_acknowledgment','retry_submission'=>false];
  return ['outcome'=>'submitted','submission_uuid'=>$data['submissionUUID'],'accepted_documents'=>$data['acceptedDocuments']??[],'rejected_documents'=>$data['rejectedDocuments']??[],'tax_valid'=>false,'retry_submission'=>false];
 }
 public function details(string $channel,string $uuid,?string $issuedAt=null):array {
  $this->configured($channel);abort_unless(preg_match('/^[A-Za-z0-9-]{1,64}$/D',$uuid),422);$token=$this->token($channel);[, $api]=$this->endpoints();
  $query=[];if($issuedAt!==null){abort_unless($channel==='receipt'&&preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?Z$/D',$issuedAt),422);$query['dateTimeIssued']=$issuedAt;}
  $path=$channel==='invoice'?'/api/v1.0/documents/':'/api/v1/receipts/';
  try{$response=$this->request()->withToken($token)->get($api.$path.$uuid.'/details',$query);}catch(\Throwable){return ['outcome'=>'unavailable','tax_valid'=>false];}
  if($response->status()===401)Cache::forget($this->tokenKey($channel,config('accounting_eta.'.$channel)));
  if($response->status()!==200)return ['outcome'=>'unavailable','http_status'=>$response->status(),'tax_valid'=>false];
  $d=$response->json();$status=strtolower($channel==='invoice'?($d['status']??''):($d['receipt']['status']??''));
  if(!in_array($status,['submitted','valid','invalid','rejected','cancelled'],true))return ['outcome'=>'unsupported_status','tax_valid'=>false];
  return ['outcome'=>$status,'tax_valid'=>$status==='valid','response_sha256'=>hash('sha256',$response->body()),'validation_results'=>$d['validationResults']??null,'document_uuid'=>$channel==='invoice'?($d['uuid']??null):($d['receipt']['uuid']??null),'internal_id'=>$channel==='invoice'?($d['internalId']??$d['document']['internalId']??null):($d['receipt']['receiptNumber']??null),'issuer_id'=>$channel==='invoice'?($d['issuerId']??$d['document']['issuer']['id']??null):($d['receipt']['seller']['sellerId']??null),'gross'=>$channel==='invoice'?($d['totalAmount']??$d['document']['totalAmount']??null):($d['receipt']['totalAmount']??null)];
 }
}
