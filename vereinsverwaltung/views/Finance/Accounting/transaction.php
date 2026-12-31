<?php declare(strict_types=1); use Kulturhus\Verein\Finance;
try{$t=($financialOriginalSource['state']??'none')==='ready'&&$financialOriginalSource['kind']==='bank'?$financialOriginalSource['row']:$finance->transactionDetail(input($_GET,'transaction'));$allocationRows=$finance->allocations($t['id'],true);$allocationReturn='transaction';$transactionPaymentReturns=($t['reversal_of']||$t['reversed_on'])?$finance->paymentReturnHistory($t['id']):[];if($t['reversal_of'])$allocationRows=$finance->allocations($t['reversal_of'],true);$offsetPair=(bool)($t['reversal_of']||$t['reversed_on']);$summaryAllocated=$offsetPair?abs((int)$t['cents']):(int)$t['allocated_cents'];$summaryRemaining=$offsetPair?0:(int)$t['remaining_cents'];}
catch(DomainException $ex){ ?><div class="error" role="alert"><?= e($ex->getMessage()) ?></div><?php return;}
$assignable=$finance->canWrite()&&!$t['reversal_of']&&!$t['reversed_on']&&$t['remaining_cents']>0;
$bankContext=bankListContext($_GET);if(!array_key_exists('account',$_GET))$bankContext['account']=$t['account_id'];$transactionContext=bankTransactionContext($t['id'],$_GET);
if(!$offsetPair&&input($_GET,'quick_match')==='1'&&$finance->canWrite()&&!isset($_GET['match_draft'])&&in_array($financialOriginalSource['state']??'none',['none','ready'],true)){
    require __DIR__.'/../Banking/quick-match.php';return;
}
$bankProofMessages=isset($nativeAccess)?(new \Kulturhus\Native\Language\Catalog($db,$nativeAccess))->messages():[];$bankProofText=static fn(string $value):string=>\Kulturhus\Native\Language\FinanceBankMessages::text($value,$bankProofMessages);
try{$bankInvoiceReturn=($nativeManagerEnabled??false)?(new \Kulturhus\Verein\Web\InvoiceReceiptReturn($db,(string)$_SESSION['actor']))->resolveBank($t['id'],$_GET):['state'=>'none'];}catch(DomainException $failure){http_response_code(in_array($failure->getCode(),[403,404,409,422,503],true)?$failure->getCode():403);echo '<p class="error" role="alert">'.e(\Kulturhus\Native\Language\FinanceReceiptMessages::text($failure->getMessage(),$bankProofMessages)).'</p>';return;}
$financeMatchRoute=['kind'=>'transaction','id'=>$t['id']];require __DIR__.'/finance-match-state.php';$transactionContext=$financeMatchContext;
try{
$transactionSource=['manual'=>'Manuell erfasst','legacy'=>'Aus bisheriger Buchhaltung übernommen','reversal'=>'Gegenbuchung','bank'=>'Von der Bank übernommen','bank_reconciled'=>'Vorhandener Umsatz mit Bankabruf abgeglichen','bank_partial_reconciled'=>'Erst teilweise mit Banknachweisen belegt'][$t['source']]??'Gespeicherter Kontoumsatz';
?>
<div class="page-heading" data-finance-match-heading><a class="icon-button" aria-label="<?= e($financeMatchText('Zurück zum Konto')) ?>" href="<?= e(url($bankContext)) ?>"><?= icon('arrow') ?></a><h1><?= e($financeMatchText($offsetPair?'Ausgeglichene Buchung':'Kontoumsatz zuordnen')) ?></h1><span class="status <?= !$summaryRemaining?'aktiv':'' ?>"><?=e($financeMatchText($transactionPaymentReturns?'Zahlung zurückgekommen':($t['reversal_of']||$t['reversed_on']?'Gegenbuchung':($t['remaining_cents']===0?'Zugeordnet':($t['allocated_cents']>0?'Teilweise zugeordnet':'Offen')))))?></span></div><?php if($finance->canWrite()&&input($_GET,'import_record')!==''): ?><div class="content"><a class="btn btn-outline theme-secondary" href="<?= e(url(bankImportContext($_GET))) ?>"><?= e($financeMatchText('Zur Bankübernahmeprüfung')) ?></a></div><?php endif ?>
<?php require __DIR__.'/bank-invoice-return.php'; ?>
<?php if($offsetPair&&!empty($t['reversal_of']??$t['reversed_by']??null)): ?>
<p class="notice"><a href="<?= e(url(bankTransactionContext($t['reversal_of']??$t['reversed_by'],$_GET))) ?>"><?= $t['reversal_of']?'Ursprüngliche Buchung ansehen':'Gegenbuchung ansehen' ?></a></p>
<?php endif ?>
<div class="content matching-layout finance-match-workspace" data-finance-match-workspace><aside><section class="card transaction-summary"><span class="muted"><?= e($t['account_name']) ?></span><h2><?= e($t['counterparty']!==''?$t['counterparty']:$financeMatchText('Kontoumsatz')) ?></h2><strong class="amount-large <?= $t['cents']<0?'negative':'positive' ?>"><?= e(euro((int)$t['cents'])) ?></strong><p><?= e($t['description']) ?></p><dl class="data-list"><dt><?= e($financeMatchText('Herkunft')) ?></dt><dd><?= e($financeMatchText($transactionSource)) ?></dd><dt><?= e($financeMatchText('Buchungsdatum')) ?></dt><dd><?= e(dateDe($t['booked_on'])) ?></dd><dt><?= e($financeMatchText($offsetPair?'Ausgeglichen':'Zugeordnet')) ?></dt><dd><?= e(euro($summaryAllocated)) ?></dd><dt><?= e($financeMatchText('Am Umsatz noch zuzuordnen')) ?></dt><dd><strong data-transaction-remaining="<?= $summaryRemaining ?>"><?= e(euro($summaryRemaining)) ?></strong></dd></dl><p class="muted"><?= e($financeMatchText($offsetPair?'Buchung und Gegenbuchung gleichen sich aus. Hier ist nichts mehr zuzuordnen.':'Bereits erfasster Kontoumsatz. Zum Zuordnen keinen zweiten Umsatz anlegen.')) ?></p><?php if(($t['bank_proved_cents']??0)>0&&($t['bank_unproved_cents']??0)>0):?><p class="notice" data-bank-proof-partial><?=e($bankProofText('Derzeit durch Banknachweise belegt'))?>: <?=e(euro((int)$t['bank_proved_cents']))?><br><?=e($bankProofText('Noch ohne Banknachweis'))?>: <?=e(euro((int)$t['bank_unproved_cents']))?></p><?php endif ?></section></aside><section>
<?php
// Only defer closed searches on a plain GET. Preserve every field and the
// existing recovery path for submitted forms, retained drafts and special routes.
$deferMatchSearches=!$financeMatchSavedPost && !$financeMatchBody && !isset($_GET['match_draft'])
    && input($_GET,'transaction')===$t['id']
    && bankReadWithoutEditors('finance','bank',$_SERVER['REQUEST_METHOD']??'GET',$_GET);
if($assignable&&$t['cents']>0&&!$financeMatchBody):
// The payer list, family hints and annual balances are only needed when
// the form is open. Keep explicit contribution references and POST recovery eager.
$duesPanel=input($_GET,'dues_panel');
if($deferMatchSearches && $duesPanel==='' && !Finance::mentionsDues($t)):
    $yearHint=Finance::duesYearHint($t);
?>
<div class="card bank-dues-links">
 <a href="<?=e(url($transactionContext+['dues_panel'=>'current']))?>#bank-dues"><?=e($financeMatchText('Mitgliedsbeitrag zuordnen'))?></a>
 <?php if(!$yearHint['multiple'] && Finance::offersPastDues($t,(int)$yearHint['year'])): ?>
 <a href="<?=e(url($transactionContext+['dues_panel'=>'former']))?>#bank-former"><?=e($financeMatchText('Beitrag {year} für ein ehemaliges Mitglied zuordnen',['year'=>$yearHint['year']]))?></a>
 <?php endif ?>
</div>
<?php else:
    try{$choices=$finance->duesPayers();}catch(DomainException){$choices=[];}
    $reviewList=false;
    require __DIR__.'/../Banking/dues-payment-form.php';
endif;
unset($duesPanel);
endif ?>
<?php require __DIR__.'/payment-tags.php';require __DIR__.'/finance-match-original.php';require __DIR__.'/../Banking/internal-movements.php'; ?>
<?php require __DIR__.'/../Banking/excess-returns.php'; ?>
<?php require __DIR__.'/transaction-group-reversal.php';require __DIR__.'/transaction-payment-return.php';require __DIR__.'/transaction-partial-return.php';require __DIR__.'/transaction-transfer-execution.php'; ?>
<?php if($assignable): ?><section class="card" id="open-receipts"><div class="section-heading"><h2><?= e($financeMatchText('Vorhandenem Beleg zuordnen')) ?></h2></div><p class="muted"><?= e($financeMatchText('Auch Teilbeträge sind möglich. Für eine Aufteilung jede Zuordnung einzeln speichern. Eine Geldspende benötigt einen Zahlungseingang.')) ?></p>
<?php if($financeMatchBody&&$finance->canWrite()):?><div class="filter-form"><label><?=e($financeMatchText('Beleg suchen'))?><input class="form-control" name="match_q" form="finance-match-original-form" value="<?=e(input($_GET,'match_q'))?>" placeholder="<?=e($financeMatchText('Name oder Bezeichnung'))?>"></label><button class="btn btn-outline theme-secondary" form="finance-match-original-form" name="match_move" value="receipt:search" formnovalidate><?=e($financeMatchText('Suchen'))?></button></div><?php else:?><form method="get" class="filter-form" data-live-search-page="match_page"><?php foreach($transactionContext as $key=>$value)if(!in_array($key,['match_q','match_page'],true))echo hidden($key,$value); ?><label><?= e($financeMatchText('Beleg suchen')) ?><input class="form-control" name="match_q" placeholder="<?= e($financeMatchText('Name oder Bezeichnung')) ?>" value="<?= e(input($_GET,'match_q')) ?>"></label><button class="btn btn-outline theme-secondary secondary"><?= e($financeMatchText('Suchen')) ?></button></form><?php endif?>
<?php $receiptCatalogue=null;$receiptError='';try{$receiptCatalogue=$finance->paymentCandidatesPage($t['id'],$_GET['match_page']??1,$_GET['match_q']??'');}catch(DomainException $failure){$receiptError=$failure->getMessage();} $candidates=$receiptCatalogue['rows']??[];if($receiptError!==''): ?><p class="error" role="alert"><?= e($financeMatchText($receiptError)) ?></p><?php endif ?>
<?php foreach($candidates as $candidate): $candidatePosted=input($_POST,'action')==='allocate'&&input($_POST,'transaction_id')===$t['id']&&input($_POST,'entry_id')===$candidate['id'];$candidateRetained=input($financeMatchBody,'action')==='allocate'&&input($financeMatchBody,'entry_id')===$candidate['id']; ?><article class="matching-candidate"><div><a class="profile-link" href="<?= e(url(['view'=>'finance','tab'=>'receipts','entry'=>$candidate['id']])) ?>"><?= e(($candidate['display_number']??sprintf('KH-%05d',$candidate['number'])).' · '.$candidate['description']) ?></a><p class="muted"><?= e($financeMatchText(Finance::KINDS[$candidate['kind']]).' · '.$candidate['counterparty']) ?><br><?= e($financeMatchText('Offener Belegbetrag:')) ?> <?= e(euro($candidate['remaining_cents'])) ?></p></div><?php if($candidateRetained): ?><a class="btn btn-outline theme-secondary" href="#finance-match-original"><?= e($financeMatchText('Ursprüngliche Auswahl oben fortsetzen')) ?></a><?php else: ?><form method="post" class="match-form"><?= csrf().hidden('action','allocate').hidden('transaction_id',$t['id']).hidden('transaction_version',$candidatePosted?input($_POST,'transaction_version'):$t['version']).hidden('entry_id',$candidate['id']).hidden('entry_version',$candidatePosted?input($_POST,'entry_version'):$candidate['version']).hidden('return_to','transaction').hidden('request_key',$candidatePosted?input($_POST,'request_key'):bin2hex(random_bytes(16))) ?><label><?= e($financeMatchText('Zuordnen (EUR)')) ?><input class="form-control" name="amount" inputmode="decimal" required value="<?= e($candidatePosted?input($_POST,'amount'):Finance::decimal(min($candidate['remaining_cents'],$t['remaining_cents']))) ?>"></label><button class="btn btn-solid theme-primary"><?= e($financeMatchText('Zuordnen')) ?></button></form><?php endif ?></article><?php endforeach ?>
<?php $receiptSearchActive=input($_GET,'match_q')!=='';
if(!$candidates&&$receiptError===''): ?>
 <?php if($receiptSearchActive): ?>
 <div class="empty-state compact" role="status">
  <p><?= e($financeMatchText('Kein offener Beleg zu diesem Suchbegriff. Prüfe die Schreibweise oder leere das Suchfeld.')) ?></p>
  <?php if(!$financeMatchBody):
   $clearReceiptSearch=$transactionContext;
   unset($clearReceiptSearch['match_q'],$clearReceiptSearch['match_page']); ?>
   <a class="btn btn-outline theme-secondary" data-receipt-search-reset href="<?= e(url($clearReceiptSearch)) ?>#open-receipts"><?= e($financeMatchText('Suche löschen')) ?></a>
  <?php endif ?>
 </div>
 <?php else: ?>
 <p class="empty-state compact"><?= e($financeMatchText('Keine passenden offenen Belege. Eine Bargeldbewegung oder einen eigenen Geldtransfer oben zuordnen; für andere Zahlungen unten einen Beleg erfassen.')) ?></p>
 <?php endif ?>
<?php endif ?>
<?php $catalogue=$receiptCatalogue;$catalogueContext=array_replace($transactionContext,['match_q'=>input($_GET,'match_q')]);$cataloguePageKey='match_page';$catalogueLabel=$financeMatchText('Belegseiten');$catalogueText=$financeMatchText;$financeMatchPagerKind='receipt';require __DIR__.'/finance-match-pager.php'; ?>
<details class="matching-create" <?= !$candidates&&!$receiptSearchActive&&$receiptError===''?'open':'' ?>><summary><?= e($financeMatchText('Kein passender Beleg? Neuen Beleg zu diesem Umsatz erfassen')) ?></summary><div class="actions"><?php foreach(($t['cents']<0?['expense'=>'Ausgabe']:['donation'=>'Geldspende','income'=>'Einnahme','contribution'=>'Beitrag']) as $kind=>$label): ?><a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(array_replace($bankContext,['tab'=>'receipts','new_entry'=>1,'kind'=>$kind,'source_transaction'=>$t['id']]))) ?>"><?= e($financeMatchText($label)) ?></a><?php endforeach ?></div><p class="muted"><?= e($financeMatchText('Name, Betrag und Datum werden vorbelegt. Danach die Zuordnung bestätigen.')) ?></p></details></section><?php endif ?>
<?php if($allocationRows||!$movements)require __DIR__.'/allocation-history.php'; ?></section></div>

<?php }finally{$_POST=$financeMatchSavedPost;} ?>
