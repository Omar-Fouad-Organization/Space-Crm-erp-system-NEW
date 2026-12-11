<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Fetch consumers create their own named Blob download; navigation keeps attachment headers. */
class FetchAccountingPdf
{
 public function handle(Request $request,Closure $next)
 {
  $response=$next($request);
  if($request->isMethod('GET')&&$request->header('X-SPACE-Download')==='fetch'
   &&$response->getStatusCode()===200
   &&str_starts_with(strtolower($response->headers->get('Content-Type','')),'application/pdf')){
   $response->headers->remove('Content-Disposition');
  }
  return $response;
 }
}
