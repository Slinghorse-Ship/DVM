<?php declare(strict_types=1);
require __DIR__.'/../../banking/FinTsReadEngine.php';
use Kulturhus\Banking\FinTsReadEngine;
$selected=['iban'=>'DE00123','account_number'=>'123','blz'=>'12345678','sub_account'=>''];
$fixture=new class{
 public string $number='DE00123',$currency='EUR',$datum='20250601';
 public float $amount=-12.34;
 public function getAccountInfo(){return $this;}
 public function getAccountNumber(){return $this->number;}
 public function getBankIdentifier(){return '12345678';}
 public function getGebuchterSaldo(){return $this;}
 public function getAmount(){return $this->amount;}
 public function getTimestamp(){return new DateTime('2025-06-01');}
 public function getCurrency(){return $this->currency;}
};
$check=static function(array $rows,?int $expected)use($selected){
 $value=FinTsReadEngine::bookedBalance($rows,$selected);
 if($value!==($expected===null?null:['date'=>'2025-06-01','cents'=>$expected]))throw new RuntimeException('Falscher Banksaldo');
};
$check([],null);$check([$fixture],-1234);$check([$fixture,$fixture],null);
$fixture->number='wrong';$check([$fixture],null);
$fixture->number='123';$fixture->amount=0;$check([$fixture],0);
$fixture->amount=42.03;$check([$fixture],4203);
$fixture->currency='USD';$check([$fixture],null);
echo "FinTS balance OK\n";
