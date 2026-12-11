<?php
namespace App\Services;
class AccountingEtaSignature {
 // OpenSSL CMS_CADES verifies the ESS signing-certificate binding; PHP does not expose its constant.
 public const CADES=0x100000;
 public function verify(string $canonical,string $base64,string $pin):string {
  $ca=config('accounting_eta.signing_ca');abort_unless(is_string($ca)&&is_file($ca)&&function_exists('openssl_cms_verify'),503,'An approved signing CA is required.');$der=base64_decode($base64,true);abort_unless($der!==false&&strlen($der)>=128&&strlen($der)<=65536&&preg_match('/^[a-f0-9]{64}$/D',$pin),422,'Use a bounded detached CADES-BES signature and reviewed certificate pin.');
  $dir=storage_path('app/private/fiscal-temporary');if(!is_dir($dir))mkdir($dir,0700,true);$files=[];
  try{foreach(['content','signature','signers']as$key){$files[$key]=tempnam($dir,'eta-');chmod($files[$key],0600);}file_put_contents($files['content'],$canonical);file_put_contents($files['signature'],$der);
   while(openssl_error_string()!==false){}$ok=@openssl_cms_verify($files['content'],OPENSSL_CMS_BINARY|OPENSSL_CMS_DETACHED|self::CADES,$files['signers'],[$ca],null,null,null,$files['signature'],OPENSSL_ENCODING_DER);while(openssl_error_string()!==false){}abort_unless($ok,422,'Fiscal signature, trust chain or CADES certificate binding is invalid.');
   preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s',file_get_contents($files['signers']),$matches);abort_unless(count($matches[0])===1,422,'Exactly one approved issuer signer is required.');$certificate=$matches[0][0];$actual=strtolower(openssl_x509_fingerprint($certificate,'sha256'));$parsed=openssl_x509_parse($certificate);abort_unless(hash_equals($pin,$actual)&&$parsed['validFrom_time_t']<=time()&&$parsed['validTo_time_t']>=time(),422,'Fiscal signer identity or validity does not match the approved profile.');return $actual;
  }finally{foreach($files as$file)if(is_file($file))unlink($file);}
 }
}
