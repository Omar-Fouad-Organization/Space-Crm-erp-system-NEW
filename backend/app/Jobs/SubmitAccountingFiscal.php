<?php
namespace App\Jobs;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\{InteractsWithQueue,SerializesModels};
class SubmitAccountingFiscal implements ShouldQueue {
 use Dispatchable,InteractsWithQueue,Queueable,SerializesModels;
 public int $tries=3;public int $timeout=60;
 public function __construct(public int $intentId,public int $actorId){}
 public function backoff():array{return [30,120,600];}
 public function handle(\App\Services\AccountingFiscalWorkflow $workflow):void{$workflow->deliver($this->intentId,$this->actorId);}
}
