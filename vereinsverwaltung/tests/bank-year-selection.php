<?php declare(strict_types=1);
function input(array $values,string $key):string{return $values[$key]??'';}
function url(array $values):string{return '?'.http_build_query($values);}
function e(string $s):string{return htmlspecialchars($s);}
$finance=new class {
    public ?string $selected=null;
    public function canWrite():bool{return false;}
    public function paymentAccounts():array{return [['id'=>'a','kind'=>'offline','name'=>'First'],['id'=>'b','kind'=>'offline','name'=>'Second'],['id'=>'c','kind'=>'cash','name'=>'Cash']];}
    public function bankYears(string $id):array{$this->selected=$id;return [];}
};
foreach([''=>'a','b'=>'b','c'=>null,'unknown'=>null] as $choice=>$expected){
    $finance->selected=null;
    $_POST=[];$_GET=['year_review'=>'1','account'=>$choice];
    ob_start();require __DIR__.'/../views/Finance/Banking/bank.php';$html=ob_get_clean();
    if($finance->selected!==$expected||str_contains($html,'Bitte ein aktives Bankkonto wählen.')!==($expected===null))throw new RuntimeException('Year review selection failed');
}
echo "PASS year review selection\n";
