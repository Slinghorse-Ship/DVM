<?php declare(strict_types=1);
if(input($_GET,'directory')==='1'||str_starts_with(input($_POST,'action'),'bank-directory-')){require __DIR__.'/fints-directory.php';return;}
if(input($_GET,'bank_import')==='1'||input($_POST,'action')==='bank-import-review'){require __DIR__.'/bank-import-review.php';return;}
$bankLedgerMessages=isset($nativeAccess)?(new \Kulturhus\Native\Language\Catalog($db,$nativeAccess))->messages():[];$bankLedgerText=static fn(string $source,array $values=[]):string=>\Kulturhus\Native\Language\BankLedgerMessages::text($source,$bankLedgerMessages,$values);
$bankProofMessages=$bankLedgerMessages;$bankProofText=static fn(string $value):string=>\Kulturhus\Native\Language\FinanceBankMessages::text($value,$bankProofMessages);
// Enable Banking remains available in the codebase for a later provider switch,
// but is intentionally hidden from the live Kulturhus UI while FinTS is used.
$enableEnvironment='PRODUCTION';
$accountRows=$preloadedFinanceAccounts??$finance->paymentAccounts();
$bankViewWritable=$finance->canWrite();
$accountId=input($_GET,'account');
if(input($_GET,'year_review')==='1'&&empty($_GET['payment_order'])){require __DIR__.'/bank-years.php';return;}
if(input($_GET,'dues_review')==='1'&&$bankViewWritable&&empty($_GET['payment_order'])){require __DIR__.'/dues-review.php';return;}
if(input($_GET,'cash_settle')==='1'&&$bankViewWritable&&empty($_GET['payment_order'])){require __DIR__.'/cash-settlement.php';return;}
$selectedAccount=null;$cashbook=null;$cashbookError='';$isCash=false;$bankCatalogue=null;$journalError='';$journal=[];$paymentEntryId=input($_GET,'entry');
$accountCreate=isset($_GET['new_account'])||input($_POST,'action')==='create-account';
$accountEdit=input($_GET,'edit_account')==='1'||in_array($_POST['action']??null,\Kulturhus\Verein\Web\AccountSettingsForm::ACTIONS,true);
// Older direct-FinTS links did not carry the source account. Resolve it from
// the approved payment order so those links remain usable and open the dialog
// instead of silently falling back to the general assignment list.
if($accountId===''&&!$accountCreate&&input($_GET,'payment_order')!==''){
 try{
  $paymentKind=input($_GET,'payment','transfer');
  $paymentService=$paymentKind==='direct-debit'
   ? new \Kulturhus\Verein\SepaOrders($db,(string)$_SESSION['actor'],\Kulturhus\Verein\MemberBankVault::fromEnvironment($db,(string)$_SESSION['actor'],\Kulturhus\Verein\ProductionRuntime::enabled()))
   : new \Kulturhus\Verein\TransferOrders($db,(string)$_SESSION['actor'],\Kulturhus\Verein\MemberBankVault::fromEnvironment($db,(string)$_SESSION['actor'],\Kulturhus\Verein\ProductionRuntime::enabled()));
  $paymentOrderData=$paymentService->get(input($_GET,'payment_order'));$accountId=(string)($paymentOrderData['account_id']??'');if($paymentEntryId==='')$paymentEntryId=(string)($paymentOrderData['entry_id']??'');
 }catch(\Throwable){$accountId='';}
}
// The FinTS dialog belongs to an already created online account. A stale
// `fints=1` link must never show the connection wizard beside the choice form.
$fintsInline=input($_GET,'fints')==='1'&&!$accountCreate&&$accountId!=='';
$paymentOnly=$fintsInline&&input($_GET,'payment_order')!=='';
try{
 if($accountId!==''){$selectedAccount=$finance->account($accountId);if($selectedAccount['kind']==='cash'){$isCash=true;$bookFrom=input($_GET,'from',max(substr(\Kulturhus\Verein\Finance::today(),0,4).'-01-01',$selectedAccount['opened_on']));$bookTo=input($_GET,'to',\Kulturhus\Verein\Finance::today());try{$cashbook=$finance->cashbookPage($accountId,$bookFrom,$bookTo,$_GET['cash_page']??1);}catch(DomainException $failure){$cashbookError=$failure->getMessage();}}}
 $journalStatus=input($_GET,'assignment');$journalQuery=input($_GET,'bank_q');
 if(!$isCash){try{$bankCatalogue=$finance->transactionsPage(['account'=>$accountId,'q'=>$_GET['bank_q']??'','assignment'=>$_GET['assignment']??'','from'=>$_GET['bank_from']??'','to'=>$_GET['bank_to']??'','direction'=>$_GET['bank_direction']??'','amount'=>$_GET['bank_amount']??''],$_GET['bank_page']??1);$journal=$bankCatalogue['rows'];}catch(DomainException $failure){$journalError=$failure->getMessage();}}

}catch(DomainException $ex){ ?><div class="error" role="alert"><?= e($bankLedgerText($ex->getMessage())) ?> <a href="?view=finance&amp;tab=bank"><?= e($bankLedgerText('Zurück zu allen Konten und Umsätzen')) ?></a></div><?php return;}
// A hand cashbox can never be connected to FinTS. Keep the wizard attached
// only to an actual bank account, including in the demo environment.
if($selectedAccount && $selectedAccount['kind']==='cash')$fintsInline=false;
$matchingPageRows=$cashbook?$cashbook['rows']:$journal;
$journalCounts=$bankCatalogue['counts']??['open'=>0,'partial'=>0,'assigned'=>0,'reversal'=>0];$bankListContext=bankListContext($_GET);$bankListContext['account']=$accountId;if($bankCatalogue)$bankListContext['bank_page']=$bankCatalogue['page'];if($cashbook)$bankListContext['cash_page']=$cashbook['page'];
?>
<?php if(!$accountCreate&&!$accountEdit&&$accountId===''&&$bankViewWritable): $manualBanks=array_values(array_filter($accountRows,static fn($a)=>$a['kind']==='offline')); if($manualBanks): ?><div class="content bank-manual-retrieval"><?php if(count($manualBanks)===1): ?><a class="btn btn-solid theme-primary" href="<?= e(url(['view'=>'finance','tab'=>'bank','account'=>$manualBanks[0]['id'],'fints'=>1])) ?>"><?= e($bankLedgerText('Bankumsätze abrufen')) ?></a><?php else: ?><details class="action-dropdown"><summary class="btn btn-solid theme-primary"><?= e($bankLedgerText('Bankumsätze abrufen')) ?></summary><div><?php foreach($manualBanks as$bank): ?><a href="<?= e(url(['view'=>'finance','tab'=>'bank','account'=>$bank['id'],'fints'=>1])) ?>"><?= e($bank['name']) ?></a><?php endforeach ?></div></details><?php endif ?></div><?php endif; endif ?>
<?php if(isset($_GET['new_transaction'])||input($_POST,'action')==='create-transaction')require __DIR__.'/../Accounting/transaction-new.php'; ?>
<?php if($accountCreate){require __DIR__.'/../Accounting/account-create.php';return;} ?>
<?php if($accountEdit&&$selectedAccount): ?><div class="content"><?php require __DIR__.'/../Accounting/finance-account-settings.php'; ?></div><?php return; endif ?>
<?php if($fintsInline)$_SESSION['fints_target_account']=$accountId; if($fintsInline): require __DIR__.'/fints-bank.php'; endif; ?>
<?php if($paymentOnly): ?><p class="content"><a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(['view'=>'finance','tab'=>'receipts']+($paymentEntryId!==''?['entry'=>$paymentEntryId]:[]))) ?>"><?= e($bankLedgerText('Zur Rechnung zurück')) ?></a></p><?php else: ?>
<div class="content bank-actions" data-bank-workspace>
 <div class="bank-shortcuts">
 <?php if(!$isCash): ?>
  <a class="btn btn-solid theme-primary" href="<?= e(url(array_replace($bankListContext,['bank_page'=>1,'assignment'=>'pending'])).'#bank-journal') ?>"><?= e($bankLedgerText('Ungeklärte Umsätze')) ?> (<?= (int)$journalCounts['open']+(int)$journalCounts['partial'] ?>)</a>
  <?php if($bankViewWritable&&!$fintsInline): ?><a class="btn btn-outline theme-secondary" href="<?= e(url(['view'=>'finance','tab'=>'bank','dues_review'=>1,'account'=>$accountId])) ?>">Beiträge prüfen</a><?php endif ?>
 <?php endif ?>
 <?php if($bankViewWritable&&!$fintsInline): ?><a class="btn btn-outline theme-secondary" href="?view=finance&amp;tab=bank&amp;cash_settle=1">Bargeld abrechnen</a><?php endif ?>
 <?php if(!$fintsInline&&!$isCash): ?><a class="btn btn-outline theme-secondary" href="<?= e(url(['view'=>'finance','tab'=>'bank','account'=>$accountId,'year_review'=>1])) ?>">Jahresabgleich</a><?php endif ?>
 </div>
 <?php if($bankViewWritable&&$matchingPageRows): ?>
 <details class="bank-auto">
  <summary><?= e($bankLedgerText('Eindeutige Treffer automatisch zuordnen')) ?></summary>
  <form method="post">
   <?= csrf().hidden('action','auto-match').hidden('account',$accountId) ?>
   <p><?= e($bankLedgerText('Geprüft werden die angezeigten Umsätze dieser Seite ({count}). Nur eindeutige Treffer werden mit vorhandenen Belegen verknüpft. Es wird kein Geld überwiesen.',['count'=>count($matchingPageRows)])) ?></p>
   <?php foreach($matchingPageRows as $selected)echo hidden('transactions[]',$selected['transaction_id']); ?>
   <button class="btn btn-solid theme-primary"><?= e($bankLedgerText('Eindeutige Zuordnungen jetzt speichern')) ?></button>
  </form>
 </details>
 <?php endif ?>
 <details class="bank-more"><summary><?= e($bankLedgerText('Hilfe und Einstellungen')) ?></summary>
 <a href="?view=finance&amp;tab=help#bank-zuordnung"><?= e($bankLedgerText('Zahlungen und Geldtransfers zuordnen – Hilfe')) ?></a>
 <?php if($bankViewWritable): ?><a href="?view=settings&amp;section=bank"><?= e($bankLedgerText('Rechnungskonto verknüpfen')) ?></a><?php endif ?>
 </details>
</div>
<div class="bank-layout"><aside class="account-list" aria-label="<?= e($bankLedgerText('Konten und Kassen')) ?>"><div class="account-list-total-wrap"><a class="account-list-total <?= !$selectedAccount?'active':'' ?>" href="?view=finance&tab=bank"><strong><?= e($bankLedgerText('Alle Konten')) ?></strong><b>Buchsaldo <?= e(euro((int)array_sum(array_column($accountRows,'balance_cents')))) ?></b></a><a class="account-list-refresh" href="<?= e(url($bankListContext)) ?>" aria-label="<?= e($bankLedgerText('Ansicht aktualisieren')) ?>" title="<?= e($bankLedgerText('Ansicht aktualisieren')) ?>"><?= icon('refresh') ?></a></div><?php $bankStatements=$finance->latestStatements(array_column(array_filter($accountRows,static fn($row)=>$row['kind']==='offline'),'id'));foreach($accountRows as $account): ?><a class="account-list-item <?= $accountId===$account['id']?'active':'' ?>" href="<?= e(url(['view'=>'finance','tab'=>'bank','account'=>$account['id']])) ?>"><span><?= icon($account['kind']==='cash'?'file':'bank') ?> <?= e($account['name']) ?></span><small><?= e($bankLedgerText($account['kind']==='cash'?'Handkasse':'Bankkonto')) ?></small><?php $statement=$account['kind']==='offline'?($bankStatements[$account['id']]??null):null; ?>
<?php if($statement): ?>
<strong><?= isset($statement['balance'])?'Banksaldo '.e(euro($statement['balance']['cents'])).' · '.e($statement['balance']['date']):'FinTS-Saldo ausstehend' ?></strong>
<small>Letzter Abruf <?= e(substr($statement['finished_at'],0,10)) ?> · <?= (int)$statement['rows_count'] ?> Umsätze</small>
<?php if($statement['earliest']): ?><small>Bankdaten ab <?= e($statement['earliest']) ?><?= isset($statement['history_days'])?' · Abrufgrenze '.$statement['history_days'].' Tage':'' ?></small><?php endif ?>
<?php if($statement['outstanding']): ?><small><?= (int)$statement['outstanding'] ?> in Prüfung</small><?php endif ?>
<?php endif ?>
<strong>Buchsaldo <?= e(euro((int)$account['balance_cents'])) ?></strong>
<?php if($statement&&!(int)$account['opening_cents']): ?><small>Summe der Buchungen ab <?= e($account['opened_on']) ?> ohne Anfangsguthaben</small><?php endif ?></a><?php endforeach ?></aside><section class="bank-main" data-bank-ledger-main>
<div class="bank-heading"><h2><?= e($selectedAccount?$selectedAccount['name']:$bankLedgerText('Alle Konten')) ?></h2><div class="actions"><?php if($selectedAccount&&$selectedAccount['kind']==='offline'): ?><a class="btn btn-outline theme-secondary" href="#fints-schedule"><?= e(\Kulturhus\Native\Language\BankDialogMessages::text('Automatischer Umsatzabruf',$bankLedgerMessages)) ?></a><?php endif ?><?php if($bankViewWritable): ?>
<?php if(!$selectedAccount&&(new \Kulturhus\Verein\FintsDirectory($db,(string)$_SESSION['actor']))->canManage()): ?>
<a class="btn btn-outline theme-secondary" href="<?= e(url(['view'=>'finance','tab'=>'bank','directory'=>1])) ?>"><?= e($bankLedgerText('FinTS-Bankenliste aktualisieren')) ?></a>
<?php endif ?>
<?php
$importEntry=bankImportContext($_GET);
if($isCash){
    // A cashbook is a return destination, never an import account.
    $importEntry=['view'=>'finance','tab'=>'bank','bank_import'=>'1','import_cash'=>$selectedAccount['id']]
        +scalarFields($_GET,['cash_page','from','to']);
}
?>
<a class="btn btn-outline theme-secondary" href="<?= e(url($importEntry)) ?>"><?= e($bankLedgerText('Bankabrufe prüfen')) ?></a><?php if($selectedAccount): ?><a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(['view'=>'finance','tab'=>'bank','account'=>$accountId,'edit_account'=>1])) ?>"><?= e($bankLedgerText('Kontoeinstellungen')) ?></a><?php endif ?><?php if($selectedAccount&&$selectedAccount['kind']==='offline'): ?><a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(['view'=>'finance','tab'=>'bank','account'=>$accountId,'fints'=>1])) ?>"><?= e($bankLedgerText('Bankumsätze abrufen')) ?></a><?php endif ?><a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(['view'=>'finance','tab'=>'bank','account'=>$accountId,'new_transaction'=>1])) ?>"><?= e($bankLedgerText('+ Kontotransaktion')) ?></a><?php if($selectedAccount): ?><details class="action-dropdown"><summary class="button secondary"><?= e($bankLedgerText($cashbook?'Kassenaktionen':'Weitere Aktionen')) ?> <?= icon('chevron') ?></summary><div><?php if($cashbook): ?><a href="#cash-export"><?= e($bankLedgerText('Kassenbuch exportieren')) ?></a><a href="#cash-close"><?= e($bankLedgerText('Kasse abschließen')) ?></a><?php endif ?><span><?= e($bankLedgerText('Anfangsbestand: {amount} ab {date}',['amount'=>euro((int)$selectedAccount['opening_cents']),'date'=>dateDe($selectedAccount['opened_on'])])) ?></span><a href="<?= e(url(['view'=>'finance','tab'=>'bank','account'=>$accountId,'edit_account'=>1])) ?>"><?= e($bankLedgerText('Kontoeinstellungen')) ?></a></div></details><details class="action-dropdown"><summary class="button"><?= e($bankLedgerText('+ Belege')) ?></summary><div><?php foreach(['expense'=>'Ausgabe','donation'=>'Geldspende','income'=>'Einnahme'] as $kind=>$label): ?><a href="<?= e(url(['view'=>'finance','tab'=>'receipts','new_entry'=>1,'kind'=>$kind,'account'=>$accountId])) ?>"><?= e($bankLedgerText($label)) ?></a><?php endforeach ?></div></details><?php endif ?><?php endif ?></div></div>
<?php if($isCash):require __DIR__.'/cashbook.php'; ?>
<?php else: ?>
<?php $bankRoute=['view'=>'finance','tab'=>'bank'];$reviewAccounts=null;require __DIR__.'/journal.php'; ?>
<script defer src="bank-journal.js?v=2"></script>
<?php endif ?></section></div>
<?php endif; ?>

<?php if(!$paymentOnly&&$selectedAccount&&$selectedAccount['kind']==='offline'): ?><div class="content"><?php require __DIR__.'/fints-schedule.php'; ?></div><?php endif ?>

<?php if(!$paymentOnly&&$selectedAccount&&$selectedAccount['kind']==='cash'){$inventorySource='cash';$inventorySourceId=$selectedAccount['id'];require __DIR__.'/../../Inventory/inventory-links.php';} ?>

<?php if(!$paymentOnly&&$selectedAccount)documentPanel($documents,'account',$selectedAccount['id']); ?>
