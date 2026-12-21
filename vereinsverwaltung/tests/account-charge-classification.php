<?php declare(strict_types=1);
use Kulturhus\Verein\Finance;
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/../src/bootstrap.php';

$closing='Abschluss per 28.02.2023 Saldo Rechnungsabschluss per 30.02.2023 incl. Abschlussbetrag 100,00 Entgelte: - 2,00';
$card='Kartendaten: Test IBAN DE'.str_repeat('0',20).'Gültig bis 12.2031 Folge-Nr. 1 Ausgabe einer Debitkarte: Jahrespreis girocard bez ahlt bis 12.2023';
$payload=static fn($family,$code)=>json_encode(['camt_entry'=>"<Ntry><BkTxCd><Domn><Cd>ACMT</Cd><Fmly><Cd>$family</Cd><SubFmlyCd>$code</SubFmlyCd></Fmly></Domn></BkTxCd></Ntry>"],JSON_THROW_ON_ERROR);
$checks=[
    'month end'=>Finance::monthlyCharge('2023-02-28',-200,$closing),
    'wrong month'=>!Finance::monthlyCharge('2023-03-31',-200,$closing),
    'wrong amount'=>!Finance::monthlyCharge('2023-02-28',-220,$closing),
    'income'=>!Finance::monthlyCharge('2023-02-28',200,$closing),
    'mixed charge'=>!Finance::monthlyCharge('2023-02-28',-200,$closing.' Zinsen'),
    'card'=>Finance::cardCharge('2023-01-30',-750,'Jahrespreis girocard',$card),
    'purchase'=>!Finance::cardCharge('2023-01-30',-750,'Kauf',$card),
    'year'=>!Finance::cardCharge('2024-01-30',-750,'Jahrespreis girocard',$card),
    'closing evidence'=>Finance::bankChargeEvidence($payload('OPCL','ACCC'),false),
    'card evidence'=>Finance::bankChargeEvidence($payload('MDOP','CHRG'),true),
    'wrong bank code'=>!Finance::bankChargeEvidence($payload('OPCL','ACCC'),true),
    'incomplete evidence'=>!Finance::bankChargeEvidence('{}',false),
];
foreach($checks as $name=>$ok)if(!$ok)throw new RuntimeException($name);
echo count($checks)." checks passed\n";
