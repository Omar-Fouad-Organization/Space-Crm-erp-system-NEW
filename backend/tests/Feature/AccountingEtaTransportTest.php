<?php
namespace Tests\Feature;
use App\Services\AccountingEtaTransport;
use Illuminate\Support\Facades\{Cache,Http};
use Illuminate\Http\Client\ConnectionException;
use Tests\TestCase;
class AccountingEtaTransportTest extends TestCase {
 private function configure(string $channel='invoice'):void {
  Cache::flush();config(['cache.default'=>'array','accounting_eta.environment'=>'preproduction','accounting_eta.'.$channel=>['enabled'=>true,'issuer_verified'=>true,'pos_verified'=>true,'client_id'=>'synthetic-client','client_secret'=>'synthetic-secret','serial'=>'SYNTH-POS','os_version'=>'synthetic-os','model'=>'1','preshared_key'=>'synthetic-pos-secret']]);Http::preventStrayRequests();
 }
 private function invoice():array{return ['documents'=>[['internalId'=>'SYNTH-INV-1','signatures'=>[['signatureType'=>'I','value'=>'SYNTHETIC-NOT-A-REAL-SIGNATURE']]]]];}
 public function test_disabled_or_missing_configuration_never_attempts_authentication():void {
  Http::preventStrayRequests();Http::fake();config(['accounting_eta.invoice.enabled'=>false]);$s=app(AccountingEtaTransport::class);$this->assertFalse($s->readiness('invoice')['ready']);try{$s->submit('invoice',$this->invoice());$this->fail('Disabled fiscal transport must not send');}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){$this->assertSame(503,$e->getStatusCode());}Http::assertNothingSent();
 }
 public function test_invoice_authentication_is_cached_and_submission_acceptance_is_not_tax_validation():void {
  $this->configure();Http::fake(['https://id.preprod.eta.gov.eg/connect/token'=>Http::response(['access_token'=>'synthetic-invoice-token','token_type'=>'Bearer','expires_in'=>3600]),'https://api.preprod.invoicing.eta.gov.eg/api/v1.0/documentsubmissions/'=>Http::response(['submissionUUID'=>'SYNTHSUBMISSION123','acceptedDocuments'=>[['uuid'=>'SYNTHDOCUMENT123','internalId'=>'SYNTH-INV-1']],'rejectedDocuments'=>[]],202),'https://api.preprod.invoicing.eta.gov.eg/api/v1.0/documents/SYNTHDOCUMENT123/details'=>Http::response(['status'=>'valid','validationResults'=>['status'=>'valid']])]);
  $s=app(AccountingEtaTransport::class);$r=$s->submit('invoice',$this->invoice());$this->assertSame('submitted',$r['outcome']);$this->assertFalse($r['tax_valid']);$this->assertFalse($r['retry_submission']);$this->assertTrue($s->details('invoice','SYNTHDOCUMENT123')['tax_valid']);$this->assertTrue($s->details('invoice','SYNTHDOCUMENT123')['tax_valid']);
  $auth=Http::recorded(fn($req)=>str_ends_with($req->url(),'/connect/token'));$this->assertCount(1,$auth);$this->assertSame('client_credentials',$auth[0][0]['grant_type']);$this->assertFalse(isset($auth[0][0]['client_secret']));$this->assertSame('Basic '.base64_encode('synthetic-client:synthetic-secret'),$auth[0][0]->header('Authorization')[0]);
 }
 public function test_receipt_pos_authentication_and_payload_contract_are_separate_from_invoice_auth():void {
  $this->configure('receipt');Http::fake(['https://id.preprod.eta.gov.eg/connect/token'=>Http::response(['access_token'=>'synthetic-pos-token','token_type'=>'Bearer','expires_in'=>3600]),'https://api.preprod.invoicing.eta.gov.eg/api/v1/receiptsubmissions'=>Http::response(['submissionUUID'=>'SYNTHRECEIPTSUB123','acceptedDocuments'=>[['uuid'=>str_repeat('a',64),'receiptNumber'=>'SYNTH-R-1']],'rejectedDocuments'=>[]],202),'https://api.preprod.invoicing.eta.gov.eg/api/v1/receipts/*'=>Http::response(['receipt'=>['status'=>'invalid']])]);
  $s=app(AccountingEtaTransport::class);$r=$s->submit('receipt',['receipts'=>[['header'=>['receiptNumber'=>'SYNTH-R-1']]],'signatures'=>[['signatureType'=>'I','value'=>'SYNTHETIC-NOT-A-REAL-SIGNATURE']]]);$this->assertSame('submitted',$r['outcome']);$this->assertCount(1,$r['accepted_documents']);$this->assertFalse($r['tax_valid']);$auth=Http::recorded(fn($req)=>str_ends_with($req->url(),'/connect/token'))[0][0];$this->assertSame('SYNTH-POS',$auth->header('posserial')[0]);$this->assertSame('synthetic-client',$auth['client_id']);$this->assertSame('synthetic-secret',$auth['client_secret']);$this->assertFalse($s->details('receipt',str_repeat('a',64),'2026-12-09T12:00:00Z')['tax_valid']);
 }
 public function test_ambiguous_submission_is_never_automatically_retried_and_errors_do_not_disclose_secrets():void {
  $this->configure();$count=0;Http::fake(function($request)use(&$count){if(str_ends_with($request->url(),'/connect/token'))return Http::response(['access_token'=>'synthetic-token-private','token_type'=>'Bearer','expires_in'=>3600]);$count++;throw new ConnectionException('synthetic-secret must never escape this transport');});
  $r=app(AccountingEtaTransport::class)->submit('invoice',$this->invoice());$this->assertSame(1,$count);$this->assertSame('unknown',$r['outcome']);$this->assertFalse($r['retry_submission']);$this->assertStringNotContainsString('synthetic-secret',json_encode($r));
 }
 public function test_throttling_duplicate_acknowledgment_and_unknown_status_remain_unvalidated():void {
  $this->configure();Http::fake(['https://id.preprod.eta.gov.eg/connect/token'=>Http::response(['access_token'=>'synthetic-token-private','token_type'=>'Bearer','expires_in'=>3600]),'https://api.preprod.invoicing.eta.gov.eg/api/v1.0/documentsubmissions/'=>Http::sequence()->push([],429,['Retry-After'=>'120'])->push(['error'=>['code'=>'DuplicateSubmission']],422)->push(['submissionUUID'=>'SYNTHACK'],202),'https://api.preprod.invoicing.eta.gov.eg/api/v1.0/documents/*'=>Http::response(['status'=>'unexpected'])]);
  $s=app(AccountingEtaTransport::class);$r=$s->submit('invoice',$this->invoice());$this->assertSame(120,$r['retry_after_seconds']);$this->assertFalse($r['retry_submission']);$this->assertSame('unknown',$s->submit('invoice',$this->invoice())['outcome']);$this->assertFalse($s->submit('invoice',$this->invoice())['tax_valid']);$this->assertSame('unsupported_status',$s->details('invoice','SYNTHDOC')['outcome']);
 }
}
