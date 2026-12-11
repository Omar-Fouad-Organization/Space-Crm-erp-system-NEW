<?php
namespace App\Services;
/** ETA serialization preserves numeric tokens and rejects duplicate/case-colliding JSON keys. */
class AccountingEtaCanonical {
 private string $json;private int $at=0;private int $depth=0;
 public function serialize(string $json):string {$this->json=$json;$this->at=0;$this->depth=0;abort_unless(strlen($json)<=1048576&&mb_check_encoding($json,'UTF-8'),422,'Use bounded UTF-8 fiscal JSON.');$this->space();abort_unless(($json[$this->at]??'')==='{',422);$out=$this->value(null);$this->space();abort_unless($this->at===strlen($json),422,'Trailing fiscal JSON data.');return $out;}
 private function space():void{while(isset($this->json[$this->at])&&str_contains(" \t\r\n",$this->json[$this->at]))$this->at++;}
 private function quoted(string $s):string{return json_encode($s,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
 private function string():array {$start=$this->at++;$escaped=false;while(isset($this->json[$this->at])){$c=$this->json[$this->at++];if($escaped){$escaped=false;continue;}if($c==='\\'){$escaped=true;continue;}if($c==='"'){$raw=substr($this->json,$start,$this->at-$start);try{$v=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(\Throwable){abort(422,'Malformed fiscal JSON string.');}return [$v,$this->quoted($v)];}}abort(422,'Unterminated fiscal JSON string.');}
 private function value(?string $arrayName):string {
  abort_if(++$this->depth>32,422,'Fiscal JSON nesting limit exceeded.');$this->space();$c=$this->json[$this->at]??'';$out='';
  if($c==='{'){$this->at++;$seen=[];$this->space();if(($this->json[$this->at]??'')==='}'){$this->at++;$this->depth--;return '';}
   while(true){$this->space();abort_unless(($this->json[$this->at]??'')==='"',422);[$key]=$this->string();$key=mb_strtoupper($key,'UTF-8');abort_if(isset($seen[$key]),422,'Duplicate or case-colliding fiscal field.');$seen[$key]=true;$this->space();abort_unless(($this->json[$this->at++]??'')===':',422);$out.=$this->quoted($key).$this->value($key);$this->space();$end=$this->json[$this->at++]??'';if($end==='}')break;abort_unless($end===',',422);}
  }elseif($c==='['){abort_unless($arrayName!==null,422);$this->at++;$this->space();if(($this->json[$this->at]??'')===']'){$this->at++;$this->depth--;return ''; }while(true){$out.=$this->quoted($arrayName).$this->value(null);$this->space();$end=$this->json[$this->at++]??'';if($end===']')break;abort_unless($end===',',422);}}
  elseif($c==='"'){[, $out]=$this->string();}
  else{abort_unless(preg_match('/\G(-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?|true|false|null)/A',$this->json,$m,0,$this->at),422,'Invalid fiscal JSON value.');$this->at+=strlen($m[0]);$out=$this->quoted($m[0]);}
  $this->depth--;return $out;
 }
 /** Only internally created decimal placeholders may become numeric JSON tokens. */
 public function encode(mixed $v):string {if($v instanceof \Brick\Math\BigDecimal)return (string)$v;if(is_array($v)){if(array_is_list($v))return '['.implode(',',array_map(fn($x)=>$this->encode($x),$v)).']';$parts=[];foreach($v as$k=>$x)$parts[]=$this->quoted((string)$k).':'.$this->encode($x);return '{'.implode(',',$parts).'}';}abort_if(is_float($v),422,'Binary floating-point fiscal amounts are forbidden.');return json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
}
