<?php
namespace App\Services;
use Carbon\CarbonImmutable;
/** Prospective source-owned anchors leave all earlier movements and rounding intact. */
class AccountingAcquisitionValuation {
 public function anchor($children):?array{$r=$children->filter(fn($c)=>isset(json_decode($c->plan,true)['valuation_anchor']))->last();return $r?['id'=>(int)$r->id,'plan'=>json_decode($r->plan,true)['valuation_anchor']]:null;}
 public function depreciated(array $root,$children):int{return ($root['historical_depreciation_minor']??0)+(int)$children->where('kind','depreciation')->sum(fn($c)=>json_decode($c->plan,true)['gross_minor']);}
 public function cost(array $root,$children):int{return $this->anchor($children)['plan']['cost_minor']??$root['cost_minor'];}
 public function depreciation(array $root,$children,string $date):int {
  $anchor=$this->anchor($children);if(!$anchor&&isset($root['historical_depreciation_minor'])){$days=max(0,min($root['historical_remaining_days'],(int)CarbonImmutable::parse($root['available_on'])->diffInDays(CarbonImmutable::parse($date))+1));return $root['historical_depreciation_minor']+($root['historical_remaining_days']?CommissionMath::proportion($root['cost_minor']-$root['historical_depreciation_minor']-$root['residual_minor'],$days,$root['historical_remaining_days']):0);}if(!$anchor){$days=max(0,min($root['useful_days'],(int)CarbonImmutable::parse($root['available_on'])->diffInDays(CarbonImmutable::parse($date))+1));return CommissionMath::proportion($root['cost_minor']-$root['residual_minor'],$days,$root['useful_days']);}
  $a=$anchor['plan'];$days=max(0,min($a['remaining_life_days'],(int)CarbonImmutable::parse($a['through_date'])->diffInDays(CarbonImmutable::parse($date))));return $a['depreciated_minor']+($a['remaining_life_days']?CommissionMath::proportion($a['cost_minor']-$a['depreciated_minor']-$root['residual_minor'],$days,$a['remaining_life_days']):0);
 }
 public function stock(array $root,$children,int $quantity=0):array {
  $anchor=$this->anchor($children);$a=$anchor['plan']??['quantity_milli'=>$root['quantity_milli'],'remaining_cost_minor'=>$root['cost_minor']];$rows=$children->filter(fn($c)=>(!$anchor||(int)$c->id>$anchor['id'])&&in_array($c->kind,['stock_issue','stock_writeoff','acquisition_return'],true));$q=(int)$rows->sum(fn($c)=>json_decode($c->plan,true)['quantity_milli']);$cost=(int)$rows->sum(fn($c)=>json_decode($c->plan,true)['gross_minor']);abort_unless($quantity>=0&&$q+$quantity<=$a['quantity_milli'],422,'Use only remaining original stock quantity.');$amount=$quantity?CommissionMath::proportion($a['remaining_cost_minor'],$q+$quantity,$a['quantity_milli'])-$cost:0;return ['quantity_milli'=>$a['quantity_milli']-$q,'remaining_cost_minor'=>$a['remaining_cost_minor']-$cost,'movement_cost_minor'=>$amount];
 }
 public function assetAnchor(array $root,$children,string $date,int $newCost):array {
  $depreciated=$this->depreciated($root,$children);abort_unless($depreciated===$this->depreciation($root,$children,$date),422,'Post depreciation through the actual amendment date first.');$days=max(0,$root['useful_days']-max(0,(int)CarbonImmutable::parse($root['available_on'])->diffInDays(CarbonImmutable::parse($date))+1));abort_unless($newCost>=$depreciated+$root['residual_minor']&&$days>0,422,'Amend only remaining depreciable cost within the original useful life.');return ['cost_minor'=>$newCost,'depreciated_minor'=>$depreciated,'through_date'=>$date,'remaining_life_days'=>$days];
 }
}
