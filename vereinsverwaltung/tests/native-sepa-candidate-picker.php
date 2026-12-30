<?php declare(strict_types=1);
use Kulturhus\Verein\{Finance,MemberBankVault,Settings};use Kulturhus\Native\Shared\Db;
require __DIR__.'/native-sepa-order-catalogue.php';
$finance=new Finance($db,'own-price-admin');$ids=[];
for($i=0;$i<503;$i++)$ids[]=$finance->createEntry(['kind'=>'contribution','category'=>'general','description'=>'Own original contribution '.$i,'counterparty'=>$i===502?'Own oldest %_! ä🙂 person':'Own person '.$i,'amount'=>'20','document_date'=>'2026-10-01','due_date'=>sprintf('2026-10-%02d',1+intdiv($i,20)),'notes'=>json_encode(['payer'=>'own-original-person'])],bin2hex(random_bytes(16)));
$foreignId=(new Finance($db,'own-price-other'))->createEntry(['kind'=>'contribution','category'=>'general','description'=>'Foreign original contribution','counterparty'=>'Foreign original person','amount'=>'30','document_date'=>'2026-10-01','due_date'=>'2026-10-01'],bin2hex(random_bytes(16)));
$before=ownOriginalDatabaseHash($db,$tables);$first=$service->candidatePage();$last=$service->candidatePage('1000000');
$check(count($service->candidates())===500&&$first['total']===503&&$first['pages']===84&&count($first['rows'])===6&&count($last['rows'])===5,'complete six-row candidate catalogue reaches all 503 originals beyond the old limit');
$all=[];for($p=1;$p<=84;$p++)array_push($all,...array_column($service->candidatePage($p)['rows'],'id'));$expected=Db::run($db,"SELECT id FROM finance_entries WHERE club_id=? AND kind='contribution' AND status='open' ORDER BY due_date,id",['own-catalog-a'])->fetchAll(PDO::FETCH_COLUMN);$check($all===$expected&&count(array_unique($all))===503,'every original candidate appears exactly once in original due-date order');
$check($first['rows']===array_slice($service->candidates(),0,6),'selected page retains all original invoice names numbers amounts and dates');
$check($service->candidatePage(1,'%_! ä🙂')['rows'][0]['id']===$ids[502]&&$service->candidatePage(1,'%_! ä🙂')['total']===1,'literal search reaches original member beyond five hundred invoices');
$check($service->candidatePage(80,'','search')['page']===1&&$service->candidatePage(1,'','next')['page']===2&&$service->candidatePage(2,'','previous')['page']===1,'server page and search navigation is independent of JavaScript');
$selection=[$first['rows'][0]['id'],$ids[502]];$check($service->selection($selection)===$selection&&$service->selection([$selection[0],$selection[0],$selection[1]])===$selection,'own selected originals survive page changes with stable deduplication');
foreach([0,'01',[],1000001]as$bad)$deny(fn()=>$service->candidatePage($bad),'malformed candidate page rejected');
foreach([[[], ''],['',[]],['','invented'],[str_repeat('a',201),''],["\xff",'']]as[$search,$move])$deny(fn()=>$service->candidatePage(1,$search,$move),'malformed search and movement rejected');
foreach([null,'not-array',[[]],[$foreignId],['missing'],array_fill(0,501,$ids[0])]as$bad)$deny(fn()=>$service->selection($bad),'invalid foreign missing or oversized selection rejected as a whole');
$check($service->selection(array_slice($ids,0,500))===array_slice($ids,0,500),'explicit five-hundred-item batch limit remains separate from full candidate catalogue');
$check(ownOriginalDatabaseHash($db,$tables)===$before,'complete searches navigation and rejected selections preserve all whole original database rows');
Db::run($db,"UPDATE finance_entries SET status='cancelled' WHERE club_id=? AND id=?",['own-catalog-a',$ids[502]]);$check($service->candidatePage(1,'%_! ä🙂')['total']===0&&$service->selection($selection)===$selection,'changed original is excluded from fresh candidates but never silently dropped from human selection');Db::run($db,"UPDATE finance_entries SET status='open' WHERE club_id=? AND id=?",['own-catalog-a',$ids[502]]);
Db::run($db,"INSERT INTO contacts(id,club_id,kind,name) VALUES('own-sepa-person','own-catalog-a','person','Own selected payer')");
Db::run($db,"INSERT INTO sepa_order_items(club_id,id,order_id,entry_id,contact_id,cents,mandate_version,mandate_reference,state,end_to_end) VALUES('own-catalog-a','own-busy-item','own-order-000',?,'own-sepa-person',2000,1,'Own original reference','active','Own original end-to-end')",[$ids[502]]);
$check($service->candidatePage()['total']===502&&$service->candidatePage(1,'%_! ä🙂')['total']===0&&$service->selection($selection)===$selection,'currently reserved invoice disappears from new candidates while original human choice stays available for explicit review');
Db::run($db,"UPDATE sepa_order_items SET state='cancelled' WHERE club_id='own-catalog-a' AND id='own-busy-item'");$check($service->candidatePage()['total']===503,'cancelled reservation restores original candidate without creating a new invoice');
Db::run($db,"UPDATE actors SET is_superuser=0 WHERE id='own-price-admin'");$deny(fn()=>$service->candidatePage(),'current payment authority withdrawal immediately stops complete invoice selection');$deny(fn()=>$service->selection($selection),'current payment authority withdrawal immediately stops retained choices');Db::run($db,"UPDATE actors SET is_superuser=1 WHERE id='own-price-admin'");
if(getenv('DVM_SEPA_CANDIDATE_PICKER_BROWSER')==='1'){
 Db::run($db,"INSERT INTO contacts(id,club_id,kind,name) VALUES('own-original-person','own-catalog-a','person','Own original payer')");Db::run($db,"INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on) VALUES('own-sepa-member','own-catalog-a','own-original-person','Own-SEPA-1','aktiv','2020-01-01')");
 Db::run($db,"INSERT INTO member_bank_config VALUES('own-catalog-a',1,0,'DE98ZZZ09999999999','Own synthetic association','Own synthetic address')");
 Db::run($db,"INSERT INTO actors(id,club_id,role,contact_id,is_superuser) VALUES('own-sepa-owner','own-catalog-a','member','own-original-person',0)");
 $session=hash('sha256','own synthetic SEPA choice session');$vault=new MemberBankVault($db,'own-sepa-owner',$key);
 $grant=static function(string$action,int$version,array$data)use($db,$session):string{$token=bin2hex(random_bytes(32));Db::run($db,'INSERT INTO member_bank_grants VALUES(?,?,?,?,?,?,?,?,?,NULL)',[hash('sha256',$token),'own-catalog-a','own-sepa-owner','own-original-person',$action,$version,MemberBankVault::payloadHash($action,$data),$session,time()+60]);return$token;};
 $bank=['holder'=>'Own original payer','iban'=>'DE89370400440532013000','bic'=>'COBADEFFXXX'];$vault->save('own-original-person',0,$bank,$grant('save',0,$bank),$session);$terms=$vault->mandateTerms('own-original-person')['payload'];$vault->mandate('own-original-person',1,$terms,$grant('mandate',1,$terms),$session);
 $finance->saveAccountSettings($account,0,true,'',true,true);(new Settings($db,'own-price-admin'))->save('bank',['account_id'=>$account,'holder'=>'Own synthetic association','iban'=>'DE12500105170648489890'],0);
 require __DIR__.'/support/catalog-pricing-browser-fixture.php';
 // Both dates are in the future. Only the second meets the 14-day notice period.
 $notice=new DateTimeImmutable(Finance::today(),new DateTimeZone('Europe/Berlin'));
 $browser=ownCatalogPricingBrowser($db,[
  'notice'=>$notice->format('Y-m-d'),'early'=>$notice->modify('+13 days')->format('Y-m-d'),
  'collection'=>$notice->modify('+14 days')->format('Y-m-d'),'account'=>$account,'first'=>$selection[0],'last'=>$ids[502]]);$original=ownOriginalDatabaseHash($db,['sepa_orders','sepa_order_items','finance_entries','finance_transactions','finance_allocations']);
 try{$p=proc_open(['node',__DIR__.'/sepa-candidate-picker-browser.mjs'],[0=>['pipe','r'],1=>['pipe','w']],$pipes);fwrite($pipes[0],json_encode($browser['input'],JSON_THROW_ON_ERROR));fclose($pipes[0]);while(($line=fgets($pipes[1]))!==false)echo$line;fclose($pipes[1]);if(proc_close($p)!==0)throw new RuntimeException('Actual SEPA picker browser failed');}finally{proc_terminate($browser['process']);proc_close($browser['process']);fclose($browser['log']);}
 $check(ownOriginalDatabaseHash($db,['sepa_orders','sepa_order_items','finance_entries','finance_transactions','finance_allocations'])===$original,'actual whole-controller selection navigation and failed preview preserve all order and finance originals');
}
echo json_encode(['checks'=>$n,'external_actions'=>0],JSON_THROW_ON_ERROR)."\n";
