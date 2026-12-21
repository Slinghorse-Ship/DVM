<?php declare(strict_types=1);
// Isolated protocol simulation. No bank, database, network or credentials.
namespace Kulturhus\Verein;
require __DIR__.'/../src/Finance/Banking/FinTsRefresh.php';
require __DIR__.'/../../banking/CamtReader.php';
final class Finance {
 public function requireActiveAccount($id):void{}
 public function accountSettings($id):array{return ['fints_read'=>1];}
 public static function today():string{return '2025-04-01';}
}
final class Iban {
 public static function normalize(string $s):string{return $s;}
}
final class BankImport {
 public function mappings():array{return [['id'=>'m','account_id'=>'local','provider'=>'fints','environment'=>'PRODUCTION','identity_hash'=>'demo']];}
 public static function identity(array $row):string{return $row['iban'];}
}
final class FinTsDialog {
 public int $calls=0;
 public function act(string $cmd,array $input,int $version):array{
  if($cmd!=='statement'||$input!==['uid'=>'test','from'=>'2025-01-02','to'=>'2025-04-01']||$version!==2)throw new \RuntimeException('Unexpected read');
  ++$this->calls;
  return ['phase'=>'tan','version'=>3,'task'=>'balance'];
 }
 public function import($account,$version,$key):array{
  if($version!==4||$account!=='local'||strlen($key)!==32)throw new \RuntimeException('Unexpected import');
  ++$this->calls;return ['state'=>'complete'];
 }
}
$session=['actor'=>'test'];$dialog=new FinTsDialog();
$advance=static function($command,$version,$phase,$extra=[])use(&$session,$dialog){
 return FinTsRefresh::advance($session,$command,['refresh_account'=>'local'],['phase'=>$phase,'version'=>$version+1]+$extra,$version,'local',new Finance(),new BankImport(),$dialog);
};
$advance('fints-start-saved',0,'select');
$account=['iban'=>'demo','uid'=>'test'];
$tan=$advance('fints-select',1,'accounts',['accounts'=>[$account]]);
if($tan['phase']!=='tan'||$dialog->calls!==1)throw new \RuntimeException('Missing TAN phase');
$ready=$advance('fints-continue',3,'ready',['selected'=>$account]);
if(($ready['refresh_complete']['state']??'')!=='complete'||$dialog->calls!==2)throw new \RuntimeException('Missing result');
$advance('fints-continue',3,'ready',['selected'=>$account]);
if($dialog->calls!==2)throw new \RuntimeException('Replay');
$advance('fints-start-saved',0,'select');
try{$advance('fints-select',1,'accounts',['accounts'=>[$account,$account]]);throw new \RuntimeException('Ambiguous');}catch(\DomainException){}
$xml='<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"><BkToCstmrStmt><Stmt><Acct><Id><IBAN>demo</IBAN></Id></Acct><Bal><Tp><CdOrPrtry><Cd>CLBD</Cd></CdOrPrtry></Tp><Amt Ccy="EUR">18.40</Amt><CdtDbtInd>DBIT</CdtDbtInd><Dt><Dt>2025-04-01</Dt></Dt></Bal></Stmt></BkToCstmrStmt></Document>';
$closing=[];
foreach(['CLAV','OPBD','CLBD'] as $type)\Kulturhus\Banking\CamtReader::rows(str_replace('CLBD',$type,$xml),'demo',$closing);
if($closing!==['2025-04-01'=>[-1840=>true]])throw new \RuntimeException('Closing balance');
echo "PASS refresh, TAN, replay, ambiguous account, CAMT\n";
