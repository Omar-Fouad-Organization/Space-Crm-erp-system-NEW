<?php
namespace App\Jobs;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
class ScanAccountingEvidence implements ShouldQueue {
 use Queueable;
 public int $tries=3;
 public int $timeout=45;
 public function __construct(public int $evidenceId){$this->onQueue('accounting-evidence');}
 public function backoff():array{return [30,120,600];}
 public function handle(\App\Services\AccountingEvidence $service):void {
  if($service->scan($this->evidenceId)==='unavailable')throw new \RuntimeException('Private financial evidence scanner unavailable; evidence remains quarantined.');
 }
}
