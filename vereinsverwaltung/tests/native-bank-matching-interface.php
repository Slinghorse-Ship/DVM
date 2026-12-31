<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');require dirname(__DIR__).'/native/bootstrap.php';require dirname(__DIR__).'/src/bootstrap.php';require __DIR__.'/support/original-database-hash.php';require dirname(__DIR__).'/src/Web/View.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry};
use Kulturhus\Verein\Finance;
use Kulturhus\Verein\Web\{FinanceMatchDraft,FinanceMatchReview};
$db=TestSupport::db();SchemaRegistry::install($db);$n=0;
$check=static function(bool $ok,string $label)use(&$n):void{if(!$ok)throw new RuntimeException($label);++$n;echo 'PASS '.$label."\n";};
$deny=static function(callable $call,string $label)use($check):void{try{$call();}catch(DomainException){$check(true,$label);return;}throw new RuntimeException('Accepted: '.$label);};
$key=static fn()=>bin2hex(random_bytes(16));
$db->exec("INSERT INTO clubs VALUES('catalogue-own','Own matching'),('catalogue-foreign','Foreign matching');INSERT INTO actors(id,club_id,role,is_superuser) VALUES('catalogue-admin','catalogue-own','member',1),('catalogue-reader','catalogue-own','member',0),('catalogue-foreign','catalogue-foreign','member',1);INSERT INTO settings_roles(club_id,id,name,description,members_access,finance_access,settings_access,version) VALUES('catalogue-own','read-catalogue','Read catalogue','','none','read',0,1);INSERT INTO settings_role_assignments VALUES('catalogue-reader','catalogue-own','read-catalogue',1)");
$f=new Finance($db,'catalogue-admin');$bank=$f->createAccount('Original bank','offline','1000','2020-01-01');$cash=$f->createAccount('Original cash','cash','100','2020-01-01');
$money=static fn(string $account,string $direction,string $amount,string $description)=>$f->createTransaction(['account'=>$account,'direction'=>$direction,'amount'=>$amount,'booked_on'=>'2021-06-01','description'=>$description],$key());
$out=$money($bank,'expense','103','Actual withdrawal with fee');$in=$money($cash,'income','100','Actual cash received');$fee=$f->createEntry(['kind'=>'expense','category'=>'general','amount'=>'3','description'=>'Actual withdrawal fee','document_date'=>'2021-06-01','due_date'=>'2021-06-01'],$key());
$route=['kind'=>'transaction','id'=>$out];$request=$key();$reason=" 0 · wirkliche Abhebung ä🙂\r\nOriginal <&> ";
$post=['action'=>'internal-link','transaction_id'=>$out,'transaction_version'=>'1','other_id'=>$in,'other_version'=>'1','amount'=>'100,00','reason'=>$reason,'request_key'=>$request];$session=[];$tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$before=ownOriginalDatabaseHash($db,$tables);
$draft=FinanceMatchDraft::capture($session,$db,'catalogue-admin',$route,$post);$nonce=$draft['id'];
$check($draft['body']===$post&&$draft['reviewed']===false&&ownOriginalDatabaseHash($db,$tables)===$before,'private original selection retains every whole raw field source version amount zero Unicode reason and retry key without any business write');
$read=FinanceMatchDraft::read($session,$db,'catalogue-admin',$route,$nonce);$check($read===$draft,'opaque source-bound nonce resumes the exact whole original selection');
$deny(fn()=>FinanceMatchDraft::read($session,$db,'catalogue-reader',$route,$nonce),'another own finance reader cannot inherit a personal pending selection');
$deny(fn()=>FinanceMatchDraft::read($session,$db,'catalogue-foreign',$route,$nonce),'foreign actor cannot inherit a personal pending selection');
$deny(fn()=>FinanceMatchDraft::read($session,$db,'catalogue-admin',['kind'=>'transaction','id'=>$in],$nonce),'another actual movement cannot silently inherit this source-bound selection');
$allocationKey=$key();
$selectCount=static fn():int=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
$startReads=$selectCount();
$allocationId=$f->allocate($out,1,$fee,1,'3',$allocationKey);
$allocationReads=$selectCount()-$startReads;
$check($allocationReads>0&&$allocationReads<=28,'one allocation uses at most 28 selects including current rights and funding');
$before=ownOriginalDatabaseHash($db,$tables);
$check($f->allocate($out,1,$fee,1,'3',$allocationKey)===$allocationId&&ownOriginalDatabaseHash($db,$tables)===$before,
    'retry after lost allocation response returns the original id without a second financial change');
$deny(fn()=>$f->linkInternalMovement($out,1,$in,1,'100,00',$reason,$request),'actual independent fee assignment makes the original withdrawal version stale');
$check(ownOriginalDatabaseHash($db,$tables)===$before&&FinanceMatchDraft::read($session,$db,'catalogue-admin',$route,$nonce)['body']===$post,'stale source refusal preserves every business row and the original submitted versions and whole personal input');
$review=FinanceMatchReview::read($db,'catalogue-admin',$post,$route);
$check((int)$review['source']['version']===2&&(int)$review['source']['remaining_cents']===10000&&(int)$review['target']['version']===1&&ownOriginalDatabaseHash($db,$tables)===$before&&!$db->inTransaction(),'conscious current review reads the actual remaining withdrawal and counterpart versions without recording money or holding a transaction');
$rechecked=FinanceMatchDraft::capture($session,$db,'catalogue-admin',$route,$post+['match_draft'=>$nonce],$review);$expected=$post;$expected['transaction_version']='2';
$check($rechecked['body']===$expected&&$rechecked['reviewed']&&ownOriginalDatabaseHash($db,$tables)===$before,'explicit review updates only the checked version and preserves the same actual source raw amount reason and original retry key');
$movement=$f->linkInternalMovement($out,2,$in,1,'100,00',$reason,$request);$before=ownOriginalDatabaseHash($db,$tables);
$check($f->linkInternalMovement($out,1,$in,1,'100,00',$reason,$request)===$movement&&ownOriginalDatabaseHash($db,$tables)===$before,'exact accepted withdrawal retry still returns its existing original before stale-version guards without another money movement');
$check($f->transactionDetail($out)['remaining_cents']===0&&$f->transactionDetail($in)['remaining_cents']===0&&$f->entry($fee)['payment_state']==='paid','withdrawal and actual cash counterpart are fully explained while the real three-euro fee alone pays its expense');
FinanceMatchDraft::finished($session,$db,'catalogue-admin',$post+['match_draft'=>$nonce]);$check(!isset($session['finance_match_drafts'][$nonce]),'a confirmed original writer closes only its own exactly bound private UI selection');
$bankIn=$money($bank,'income','50','Actual deposited cash');$cashPost=['action'=>'internal-cash','transaction_id'=>$bankIn,'transaction_version'=>'1','cash_account'=>$cash,'cash_date'=>'2021-06-01','amount'=>'0','reason'=>"0 <&> ä🙂\n",'cash_confirm'=>'1','request_key'=>$key()];$cashRoute=['kind'=>'transaction','id'=>$bankIn];$before=ownOriginalDatabaseHash($db,$tables);
$cashReview=FinanceMatchReview::read($db,'catalogue-admin',$cashPost,$cashRoute);$cashDraft=FinanceMatchDraft::capture($session,$db,'catalogue-admin',$cashRoute,$cashPost,$cashReview);
$check($cashDraft['body']['amount']==='0'&&$cashDraft['body']['cash_confirm']===''&&$cashDraft['body']['reason']===$cashPost['reason']&&ownOriginalDatabaseHash($db,$tables)===$before,'current cash review preserves literal invalid zero and whole reason, clears old cash consent and creates no provisional cash transaction');
$cashPost['amount']='50,00';$cashPost['cash_confirm']='1';$cashPost['match_draft']=$cashDraft['id'];$cashMovement=$f->recordCashMovement($bankIn,1,$cash,'2021-06-01','50,00',$cashPost['reason'],$cashPost['request_key']);$before=ownOriginalDatabaseHash($db,$tables);
$check($f->recordCashMovement($bankIn,1,$cash,'2021-06-01','50,00',$cashPost['reason'],$cashPost['request_key'])===$cashMovement&&ownOriginalDatabaseHash($db,$tables)===$before,'accepted actual cash deposit retries its same derived cash transaction and original transfer exactly once');
$deny(fn()=>FinanceMatchReview::read($db,'catalogue-reader',$post,$route),'current finance reader cannot approve a fresh matching review');
$deny(fn()=>FinanceMatchReview::read($db,'catalogue-foreign',$post,$route),'foreign write actor cannot review known source and counterpart identifiers');
$db->beginTransaction();try{$deny(fn()=>FinanceMatchReview::read($db,'catalogue-admin',$post,$route),'review never commits or borrows an unrelated caller transaction');$check($db->inTransaction(),'rejected nested review leaves its caller transaction open');}finally{$db->rollBack();}
$before=ownOriginalDatabaseHash($db,$tables);$state=FinanceMatchDraft::view($session,$db,'catalogue-admin',$cashRoute,[],['match_draft'=>$cashDraft['id']]);$check($state['restored']&&$state['draft']['body']['reason']===$cashPost['reason']&&ownOriginalDatabaseHash($db,$tables)===$before,'ordinary GET paging can restore private whole input using only the opaque nonce without financial writes');
$beforeSession=$session;$deny(fn()=>FinanceMatchDraft::discard($session,$db,'catalogue-foreign',$cashRoute,$cashDraft['id']),'foreign actor cannot discard another personal source selection');$check($session===$beforeSession,'rejected foreign discard preserves the entire private draft store');
$browse=$cashPost;$browse['match_draft']=$cashDraft['id'];$browse['amount']='50,001';$browse['reason']="0 neue ganze Eingabe <&> ä🙂\r\n";$browse['match_move']='own:search';$browse['own_q']='0';$before=ownOriginalDatabaseHash($db,$tables);
$next=FinanceMatchDraft::navigate($session,$db,'catalogue-admin',$cashRoute,$browse,['view'=>'finance','tab'=>'bank','transaction'=>$bankIn,'bank_q'=>'earlier original filter','bank_page'=>'4']);
$resumed=FinanceMatchDraft::read($session,$db,'catalogue-admin',$cashRoute,$next['match_draft']);$query=http_build_query($next);
$check($resumed['body']['amount']==='50,001'&&$resumed['body']['reason']===$browse['reason']&&$resumed['body']['transaction_version']==='1'&&$next['own_q']==='0'&&$next['own_page']==='1'&&$next['bank_page']==='4'&&ownOriginalDatabaseHash($db,$tables)===$before,'whole-form source search preserves edited invalid amount raw reason literal zero original checked version and original bank list page without money writes');
$check(!str_contains($query,$browse['request_key'])&&!str_contains($query,rawurlencode($browse['reason']))&&!str_contains($query,'50%2C001'),'private matching input and original retry key never enter source search URLs');
$browse['match_move']='own:page:999999';$next=FinanceMatchDraft::navigate($session,$db,'catalogue-admin',$cashRoute,$browse,$next);
$check($next['own_page']==='999999'&&FinanceMatchDraft::read($session,$db,'catalogue-admin',$cashRoute,$next['match_draft'])['body']===$resumed['body']&&ownOriginalDatabaseHash($db,$tables)===$before,'whole page navigation retains the exact current unsaved selection and never silently refreshes original versions');
$browse['match_move']='all:search';$browse['match_q']='0 raw receipt search';$next=FinanceMatchDraft::navigate($session,$db,'catalogue-admin',$cashRoute,$browse,$next);
$check($next['match_q']==='0 raw receipt search'&&$next['match_page']==='1'&&$next['own_q']==='0'&&$next['own_page']==='1'&&ownOriginalDatabaseHash($db,$tables)===$before,'implicit Enter in a retained form can update both actual search areas without invoking any financial writer');
$check(!isset(bankListContext(['match_draft'=>$cashDraft['id']])['match_draft'])&&!isset(bankTransactionContext($out,['transaction'=>$bankIn,'match_draft'=>$cashDraft['id']])['match_draft'])&&bankTransactionContext($bankIn,['transaction'=>$bankIn,'match_draft'=>$cashDraft['id']])['match_draft']===$cashDraft['id'],'opaque selection navigation stays on its exact current source and is not inherited by the bank list or a counterpart link');
$unicodeName=str_repeat('ä',150);$unicodeAccount=$f->createAccount($unicodeName,'offline','0','2020-01-01');$check($f->account($unicodeAccount)['name']===$unicodeName,'actual account creation accepts exactly150 Unicode characters rather than a shorter byte limit');
$f->saveAccountSettings($unicodeAccount,0,true,'',true,false,str_repeat('ü',150));$check($f->account($unicodeAccount)['name']===str_repeat('ü',150),'actual unused account editing preserves the complete150-character Unicode name');
$before=ownOriginalDatabaseHash($db,$tables);$deny(fn()=>$f->createAccount(str_repeat('🙂',151),'offline','0','2020-01-01'),'whole overlong Unicode account name is rejected');$deny(fn()=>$f->saveAccountSettings($unicodeAccount,1,true,'',true,false,str_repeat('ö',151)),'whole overlong Unicode account edit is rejected');$check(ownOriginalDatabaseHash($db,$tables)===$before,'rejected Unicode account limits leave every whole original row untouched');
$uiSource=$f->createTransaction(['account'=>$bank,'direction'=>'income','amount'=>'70','booked_on'=>'2021-06-01','counterparty'=>'0','description'=>'Ursprüngliche Zuordnung <&> ä🙂'],$key());
$uiEntry=$f->createEntry(['kind'=>'income','category'=>'general','amount'=>'100','description'=>'Original selected receipt <&> ä🙂','document_date'=>'2021-06-01','due_date'=>'2021-06-01'],$key());
$uiPost=['action'=>'allocate','transaction_id'=>$uiSource,'transaction_version'=>'1','entry_id'=>$uiEntry,'entry_version'=>'1','amount'=>'17,03','request_key'=>$key(),'return_to'=>'transaction'];$uiSession=['actor'=>'catalogue-admin','csrf'=>str_repeat('a',64)];
$nativeAccess=(new \Kulturhus\Native\Integration\ManagerBridge($db,'catalogue-admin','native',static fn()=>null))->access();$catalog=new \Kulturhus\Native\Language\Catalog($db,$nativeAccess);$catalog->select('en');
$render=static function(array $query,array $post,array &$browserSession,?array $review=null)use($db,$f,$nativeAccess):DOMXPath{
    $saved=[$_GET,$_POST,$_SESSION??[]];$_GET=['view'=>'finance','tab'=>'bank']+$query;$_POST=$post;$_SESSION=$browserSession;$finance=$f;$financeMatchReviewState=$review;
    ob_start();try{require dirname(__DIR__).'/views/Finance/Accounting/transaction.php';$html=ob_get_clean();}catch(Throwable $failure){ob_end_clean();throw $failure;}finally{$browserSession=$_SESSION;[$_GET,$_POST,$_SESSION]=$saved;}
    $dom=new DOMDocument();$dom->loadHTML('<meta charset="utf-8">'.$html,LIBXML_NOERROR|LIBXML_NOWARNING);return new DOMXPath($dom);
};
$before=ownOriginalDatabaseHash($db,$tables);$view=$render(['transaction'=>$uiSource,'match_q'=>'not in this receipt search'],$uiPost,$uiSession);
$original=$view->query('//form[@data-finance-match-form]')->item(0);$uiNonce=$view->evaluate('string(.//input[@name="match_draft"]/@value)',$original);
$check($original!==null&&$view->evaluate('string(.//input[@name="entry_id"]/@value)',$original)===$uiEntry&&$view->evaluate('string(.//input[@name="amount"]/@value)',$original)==='17,03'&&$view->evaluate('string(.//input[@name="entry_version"]/@value)',$original)==='1','actual filtered receipt view retains the exact separately chosen original source amount and checked version outside its current candidate page');
$check($view->evaluate('string(//section[contains(@class,"transaction-summary")]/h2)')==='0'&&str_contains($view->evaluate('string(//*[@data-finance-match-original])'),'Original selected receipt <&> ä🙂'),'actual English matching interface preserves literal-zero bank name and whole original Unicode receipt wording');
$check($view->evaluate('string(.//button[1]/@name)',$original)==='match_move'&&$view->query('//*[@name="match_q" and @form="finance-match-original-form"]')->length===1,'actual retained original form defaults Enter to pure source search and associates no-script search with the complete original input');
$view=$render(['transaction'=>$uiSource,'match_q'=>'another page','match_draft'=>$uiNonce],[],$uiSession);$check($view->evaluate('string(//form[@data-finance-match-form]//input[@name="request_key"]/@value)')===$uiPost['request_key']&&ownOriginalDatabaseHash($db,$tables)===$before,'actual GET search restores the original personal source and retry key while every complete business row remains unchanged');
$check(!$view->query('//*[@data-receipt-search-reset]')->length&&!$view->query('//*[@id="open-receipts"]//details[@class="matching-create" and @open]')->length,
    'a filtered miss keeps the retained draft search controls without a link that drops edits');
$miss=$render(['transaction'=>$uiSource,'match_q'=>'absent-needle','match_page'=>'2','bank_q'=>'Origin','own_page'=>'3','unexpected'=>'ignore'],[],$uiSession);
$reset=$miss->evaluate('string(//*[@data-receipt-search-reset]/@href)');
parse_str((string)parse_url($reset,PHP_URL_QUERY),$back);
$check(str_contains($miss->evaluate('string(//*[@id="open-receipts"])'),'No open receipts match this search.')
    &&!$miss->query('//*[@id="open-receipts"]//details[@class="matching-create" and @open]')->length,'a filtered miss does not suggest a missing receipt');
$check(($back['transaction']??null)===$uiSource&&($back['bank_q']??null)==='Origin'&&($back['own_page']??null)==='3'
    &&!array_intersect(['match_q','match_page','unexpected'],array_keys($back))&&parse_url($reset,PHP_URL_FRAGMENT)==='open-receipts',
    'clear only the receipt filter and its page within the same transaction');
$badSearch=$render(['transaction'=>$uiSource,'match_q'=>['invalid']],[],$uiSession);
$check($badSearch->query('//*[@id="open-receipts"]//*[@role="alert"]')->length===1
    &&!$badSearch->query('//*[@data-receipt-search-reset] | //*[@id="open-receipts"]//details[@class="matching-create" and @open]')->length,
    'a rejected lookup is not an empty catalogue');
$paidOther=$money($bank,'income','100','Actual independent receipt payment');$f->allocate($paidOther,1,$uiEntry,1,'100',$key());$before=ownOriginalDatabaseHash($db,$tables);$view=$render(['transaction'=>$uiSource,'match_q'=>'not in this receipt search','match_draft'=>$uiNonce],[],$uiSession);
$check($view->evaluate('string(//form[@data-finance-match-form]//input[@name="entry_id"]/@value)')===$uiEntry&&$view->evaluate('string(//form[@data-finance-match-form]//input[@name="entry_version"]/@value)')==='1'&&$f->entry($uiEntry)['payment_state']==='paid'&&ownOriginalDatabaseHash($db,$tables)===$before,'a concurrently paid original remains visible with its originally submitted stale version instead of silently choosing a different unpaid receipt');
$deny(fn()=>$f->allocate($uiSource,1,$uiEntry,1,'17,03',$uiPost['request_key']),'concurrently paid old selection still cannot allocate another payment');
$check(ownOriginalDatabaseHash($db,$tables)===$before,'refusing the retained concurrent original preserves every whole money and receipt record');
$explicit=$money($bank,'income','54','Mitgliedsbeitrag für 2022');
$ambiguous=$money($bank,'income','53','Sommer 2021 und 2022');
$check(Finance::mentionsDues($f->transactionDetail($explicit)) && !Finance::mentionsDues($f->transactionDetail($ambiguous)),
    'the same payment description opens dues as in the contribution review');
$explicitView=$render(['transaction'=>$explicit],[],$uiSession);
$check($explicitView->query('//*[@data-past-dues]//input[@name="dues_year" and @value="2022"]')->length===1
    && $explicitView->query('//*[contains(@class,"bank-dues-links")]')->length===0,
    'an explicit fee immediately shows the forms for the referenced year instead of the booking year');
$ambiguousView=$render(['transaction'=>$ambiguous],[],$uiSession);
$check($ambiguousView->query('//a[contains(@href,"dues_panel=current")]')->length===1
    && $ambiguousView->query('//a[contains(@href,"dues_panel=former")]')->length===0,
    'multiple years never open a former-member form for a guessed year');
$check($ambiguousView->query('//a[contains(@href,"partial_panel=1")]')->length===1
    && $ambiguousView->query('//a[contains(@href,"own_page=1")]')->length===1
    && $ambiguousView->query('//*[@data-partial-return-workspace or @name="own_q"]')->length===0,
    'an ordinary payment initially offers links without rendering either hidden catalogue');
$partialView=$render(['transaction'=>$ambiguous,'partial_panel'=>'1'],[],$uiSession);
$check($partialView->query('//*[@data-partial-return-workspace and @open]//form[@data-partial-return]')->length===1
    && $partialView->query('//*[@name="own_q"]')->length===0,
    'requesting partial refunds leaves the transfer catalogue closed');
$transferView=$render(['transaction'=>$ambiguous,'own_page'=>'1'],[],$uiSession);
$check($transferView->query('//*[@id="own-movement"]//details[@open]//input[@name="own_q"]')->length===1
    && $transferView->query('//*[@data-partial-return-workspace]')->length===0,
    'requesting an internal transfer leaves the partial return catalogue closed');
if(getenv('DVM_BANK_MATCHING_BROWSER')==='1')require __DIR__.'/support/bank-matching-browser-fixture.php';
$manualId=$f->createEntry(['kind'=>'income','category'=>'general','amount'=>'9','description'=>'Concurrent payment','document_date'=>'2021-06-01','due_date'=>'2021-06-01'],$key());
$f->recordPayment($manualId,1,$bank,'2021-06-02','2.50');
$before=ownOriginalDatabaseHash($db,$tables);
$deny(fn()=>$f->recordPayment($manualId,1,$cash,'2021-06-03','3.50'),'stale manual payment refused after a partial payment');
$manualView=static function(string $version)use($db,$f,$manualId,$cash,$uiSession,$nativeAccess):DOMXPath{
    $saved=[$_GET,$_POST,$_SESSION??[]];$_SESSION=$uiSession;$finance=$f;$r=$f->entry($manualId);
    $_GET=['view'=>'finance','tab'=>'receipts','entry'=>$manualId,'manual_payment'=>'1','q'=>'Concurrent','page'=>'2','unexpected'=>'ignored'];
    $_POST=['action'=>'record-payment','id'=>$manualId,'version'=>$version,'amount'=>'3,50','paid_on'=>'2021-06-03','account'=>$cash,'new_movement'=>'1'];
    ob_start();
    try{require dirname(__DIR__).'/views/Finance/Accounting/entry-payments.php';$html=ob_get_clean();}
    catch(Throwable $failure){ob_end_clean();throw $failure;}
    finally{[$_GET,$_POST,$_SESSION]=$saved;}
    $dom=new DOMDocument();$dom->loadHTML('<meta charset="utf-8">'.$html,LIBXML_NOERROR|LIBXML_NOWARNING);return new DOMXPath($dom);
};
$old=$manualView('1');
$reload=$old->query('//form[@method="get" and @action="#manual-payment" and .//*[@data-payment-reload]]')->item(0);
$summary=$old->evaluate('string(//*[@id="manual-payment"]//*[@role="alert"])');
$check($reload&&!$old->query('//*[@id="manual-payment"]//*[@name="new_movement"]')->length
    &&str_contains($summary,'The receipt has changed')&&str_contains($summary,'6,50')&&str_contains($summary,'3,50')
    &&str_contains($summary,'Original cash')&&str_contains($summary,'03.06.2021'),'stale manual input becomes a read-only comparison with current balance');
$fields=[];foreach($old->query('.//input',$reload)as $input)$fields[$input->getAttribute('name')]=$input->getAttribute('value');
ksort($fields);
$check($fields===['entry'=>$manualId,'manual_payment'=>'1','page'=>'2','q'=>'Concurrent','tab'=>'receipts','view'=>'finance'],
    'reload keeps only the receipt and filter context without posting a payment');
$current=$manualView('2');
$check(!$current->query('//*[@data-payment-reload]')->length&&$current->query('//*[@id="manual-payment"]//input[@name="amount" and @value="3,50"]')->length===1
    &&ownOriginalDatabaseHash($db,$tables)===$before,'current manual input stays editable without writing any record');
echo json_encode(['suite'=>'native-bank-matching-interface','checks'=>$n,'external_actions'=>0],JSON_THROW_ON_ERROR)."\n";
