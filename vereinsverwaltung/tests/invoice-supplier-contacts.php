<?php declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';require_once __DIR__.'/../src/Finance/Invoices/InvoiceSupplierContacts.php';
require_once __DIR__.'/../src/Web/InvoiceEntryChoices.php';
use Kulturhus\Verein\Web\InvoiceEntryChoices;
use Kulturhus\Verein\{Database,InvoiceInbox,InvoiceSupplierContacts,Documents,Finance};
$db=\Kulturhus\Verein\Tests\MySqlFixture::connect(':memory:');Database::migrate($db);if(!Database::tableExists($db,'finance_supplier_contacts'))throw new RuntimeException('MySQL schema missing finance_supplier_contacts');
$db->exec("INSERT INTO clubs VALUES('a','A'),('b','B');INSERT INTO actors(id,club_id,role) VALUES('writer','a','members'),('cash','a','treasurer'),('member','a','member');INSERT INTO actor_capabilities VALUES('writer','local_finance');INSERT INTO contacts(id,club_id,kind,name) VALUES('firm','a','organisation','Example supplier'),('person','a','person','Example person'),('foreign','b','organisation','Foreign company');");
$n=0;function check($ok,$label){global $n;if(!$ok)throw new RuntimeException($label);++$n;echo "PASS $label\n";}function denied($f,$label){try{$f();}catch(DomainException){check(true,$label);return;}throw new RuntimeException($label);}
$service=new InvoiceSupplierContacts($db,'writer');check(count($service->options())===1&&$service->options()[0]['id']==='firm','only readable same-club companies');denied(fn()=>(new InvoiceSupplierContacts($db,'cash'))->options(),'finance without contact read denied');denied(fn()=>(new InvoiceSupplierContacts($db,'member'))->options(),'member without finance write denied');denied(fn()=>$service->checked('person',1),'person cannot be company');denied(fn()=>$service->checked('foreign',1),'foreign company denied');denied(fn()=>$service->checked('firm',9),'stale company denied');
$insert=$db->prepare('INSERT INTO contacts(id,club_id,kind,name,address,archived_at) VALUES(?,?,?,?,?,?)');
$issuer='Müller & Söhne GmbH & Co. KG';
foreach(['a','b'] as $club)$insert->execute(['org-'.$club,$club,'organisation',$issuer,"Weg 1\n12345 Testort",null]);
$insert->execute(['archived','a','organisation',$issuer,'Weg 2',gmdate('c')]);
$insert->execute(['not-company','a','person',$issuer,'Weg 3',null]);
foreach(['Müller&Söhne GmbH und Co KG','MÜLLER   & Söhne G.m.b.H. & Co. KG',$issuer] as $variant){
 $match=$service->issuerMatches($variant);
 check($match['total']===1&&$match['suppliers'][0]['id']==='org-a','unique visible company despite spelling, foreign club and archive');
}
foreach(['Muller & Söhne GmbH & Co. KG','Müller & Söhne GmbH','Müller','Müller & Söhne OHG','Müller %'] as $other)
 check($service->issuerMatches($other)['total']===0,'no automatic match by partial name, wildcard, accent or other legal form');
$db->prepare('INSERT INTO supplier_bank_details VALUES(?,?,?,?,?,?)')->execute(['a','org-a','DE89370400440532013000','','writer',gmdate('c')]);
$proposal=fn($name,$iban='',$actor='writer')=>InvoiceEntryChoices::issuerProposal($db,$actor,
 ['state'=>'ready','fields'=>['Rechnungssteller'=>$name,'IBAN'=>$iban]],false);
check($proposal($issuer,'de89 3704 0044 0532 0130 00')[1]['id']==='org-a','matching bank allows preselection on initial page');
check($proposal($issuer,'DE12500105170648489890')[1]===null,'different bank requires manual selection');
foreach(['12345'=>true,'54321'=>false] as $zip=>$select){
 $fields=['Rechnungssteller'=>$issuer,'Anschrift Rechnungssteller'=>"Weg 1\n$zip Testort"];
 check((InvoiceEntryChoices::issuerProposal($db,'writer',['state'=>'ready','fields'=>$fields],true)[1]!==null)===$select,'address conflict requires review');
}
check($proposal('Unknown')[1]===null&&$proposal($issuer,'','cash')[0]===null,'unknown and unreadable contacts have no proposal');
$insert->execute(['family','a','organisation','Papier-Test GmbH & Co. Muster KG','Weg 5',null]);
check($service->issuerMatches('Papier‑Test GmbH & Co Muster KG')['total']===1,'optional Co punctuation before a family name');
check($service->issuerMatches('Papier-Test GmbH & Co Andere KG')['total']===0,'family names within the legal form must still match');
$insert->execute(['duplicate','a','organisation','Müller&Söhne GmbH & Co KG','Weg 4',null]);
$match=$service->issuerMatches($issuer);
check($proposal($issuer)[1]===null,'namesakes are never preselected');
check($match['total']===2&&count(array_unique(array_column($match['suppliers'],'address')))===2,'namesakes remain ambiguous even when one spelling is exact');
foreach(['cash','member'] as $actor)denied(fn()=>(new InvoiceSupplierContacts($db,$actor))->issuerMatches($issuer),'matching requires finance writing and contact access');
$docs=new Documents($db,'writer');$inbox=new InvoiceInbox($db,'writer');$key=fn()=>bin2hex(random_bytes(16));$upload=fn()=>$docs->upload('test.xml','<Invoice xmlns="urn:synthetic:test"/>',['title'=>'Synthetic invoice','kind'=>'receipt','scope'=>'finance','links'=>[]],$key());$bill=['description'=>'Synthetic expense','counterparty'=>'Wrong text','amount'=>'12,00','category'=>'general','document_date'=>'2026-09-07','due_date'=>'2026-09-30','supplier_contact'=>'firm','supplier_version'=>'1'];$doc=$upload();$request=$key();$entry=$inbox->create($doc,1,$bill,$request,'general','R1');check((new Finance($db,'writer'))->entry($entry)['counterparty']==='Example supplier','selected name becomes initial invoice snapshot');check($service->forEntry($entry)['contact_id']==='firm','expense linked to contact');check($inbox->create($doc,1,$bill,$request,'general','R1')===$entry&&$db->query('SELECT COUNT(*) FROM finance_supplier_contacts')->fetchColumn()==1,'same save idempotent');$db->exec("UPDATE contacts SET name='Renamed supplier',version=2 WHERE id='firm'");check($service->forEntry($entry)['supplier_name']==='Example supplier','later contact rename does not overwrite invoice snapshot');$count=$db->query('SELECT COUNT(*) FROM finance_entries')->fetchColumn();denied(fn()=>$inbox->create($upload(),99,array_replace($bill,['supplier_version'=>'2']),$key(),'general','R2'),'stale original rejected');check($db->query('SELECT COUNT(*) FROM finance_entries')->fetchColumn()===$count,'original conflict rolls back expense');check(\Kulturhus\Verein\Tests\MySqlFixture::integrity($db)==='ok','database integrity');echo "$n supplier contact checks passed; isolated only\n";

