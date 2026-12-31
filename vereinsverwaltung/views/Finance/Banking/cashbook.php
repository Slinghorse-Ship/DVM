<?php declare(strict_types=1);
$reversed=$cashbookError==='Von-Datum liegt nach Bis-Datum.';
$beforeOpening=$cashbookError==='Kassenzeitraum prüfen: Beginn frühestens bei Kontoeröffnung.';
$pageInvalid=$cashbookError==='Seite als ganze Zahl zwischen 1 und 1000000 eingeben.';
?>
<section class="cashbook-workspace" id="cashbook-period" data-cashbook-interface>
<form method="get" class="book-filter" data-cashbook-filter><?= hidden('view','finance').hidden('tab','bank').hidden('account',$accountId) ?>
<label><?=e($bankLedgerText('Von'))?><input class="form-control" type="date" name="from"<?php if($reversed||($beforeOpening&&$bookFrom<$selectedAccount['opened_on'])):?> aria-invalid="true" aria-describedby="cashbook-filter-error"<?php endif?> required min="<?=e($selectedAccount['opened_on'])?>" value="<?=e($bookFrom)?>"></label>
<label><?=e($bankLedgerText('Bis'))?><input class="form-control" type="date" name="to"<?php if($reversed||($beforeOpening&&$bookTo<$selectedAccount['opened_on'])):?> aria-invalid="true" aria-describedby="cashbook-filter-error"<?php endif?> required value="<?=e($bookTo)?>"></label>
<label><?=e($bankLedgerText('Seite'))?><input class="form-control" name="cash_page"<?php if($pageInvalid):?> aria-invalid="true" aria-describedby="cashbook-filter-error"<?php endif?> inputmode="numeric" required value="<?=e($cashbook?(string)$cashbook['page']:input($_GET,'cash_page','1'))?>"></label>
<button class="btn btn-outline theme-secondary"><?=e($bankLedgerText('Zeitraum anzeigen'))?></button></form>
<?php if($cashbookError!==''):?>
<p class="error" id="cashbook-filter-error" role="alert" data-cashbook-error>
<?php if($beforeOpening):?>
<?=e($bankLedgerText('Diese Kasse wurde am {date} eröffnet. Wähle für beide Felder diesen Tag oder ein späteres Datum.',['date'=>dateDe($selectedAccount['opened_on'])]))?>
<?php else:?>
<?=e($bankLedgerText($cashbookError))?>
<?php endif?>
</p>
<?php if($reversed):?>
<div class="actions">
<a class="btn btn-outline theme-secondary" data-cashbook-swap
   href="<?=e(url(array_replace($bankListContext,['from'=>$bookTo,'to'=>$bookFrom,'cash_page'=>1])).'#cashbook-period')?>">
<?=e($bankLedgerText('Daten tauschen und anzeigen'))?></a>
</div>
<?php endif?>
<?php else:?>
<h3><?=e($bankLedgerText('Gesamter Kassenzeitraum'))?></h3>
<p class="cashbook-explanation"><?=e($bankLedgerText('Die Summen und der CSV-Export umfassen den ganzen Zeitraum. Bargeldzugänge und -abgänge enthalten auch eigene Geldtransfers; sie sind keine steuerliche Einnahmen-Ausgaben-Auswertung.'))?></p>
<div class="cash-stats" data-cashbook-period-totals>
<div><small><?=e($bankLedgerText('Übertrag'))?></small><strong><?=e(euro($cashbook['opening']))?></strong></div>
<div><small><?=e($bankLedgerText('Bareinnahmen'))?></small><strong class="positive"><?=e(euro($cashbook['income']))?></strong></div>
<div><small><?=e($bankLedgerText('Barausgaben'))?></small><strong class="negative"><?=e(euro($cashbook['expense']))?></strong></div>
<div><small><?=e($bankLedgerText('Endbestand'))?></small><strong><?=e(euro($cashbook['closing']))?></strong></div></div>
<?php $catalogue=$cashbook;$catalogueContext=$bankListContext;$cataloguePageKey='cash_page';$catalogueLabel=$bankLedgerText('Kassenbuchseiten');$catalogueText=$bankLedgerText;require __DIR__.'/catalogue-pager.php';?>
<dl class="cashbook-page-carry"><dt><?=e($bankLedgerText('Übertrag dieser Seite'))?></dt><dd data-cashbook-page-opening><?=e(euro($cashbook['page_opening']))?></dd></dl>
<?php if(!$cashbook['rows']):?><p role="status"><?=e($bankLedgerText('Keine Bargeldbewegungen in diesem Zeitraum.'))?></p><?php else:?>
<ol class="cashbook-entries" start="<?=($cashbook['page']-1)*$cashbook['size']+1?>">
<?php
// Keep the actual period even when this page opened with default dates.
$cashReceiptContext=$bankListContext+['from'=>$bookFrom,'to'=>$bookTo];
foreach($cashbook['rows'] as $r):?>
<li><article class="cashbook-entry" id="cashbook-<?=e($r['transaction_id'])?>" tabindex="-1" data-cashbook-transaction="<?=e($r['transaction_id'])?>">
<div class="cashbook-entry-heading"><h4><?=e(dateDe($r['day']))?> · <?=e($r['counterparty'])?></h4><strong class="<?=$r['cents']<0?'negative':'positive'?>"><?=e(euro((int)$r['cents']))?></strong></div>
<p class="cashbook-purpose"><?=e($r['description'])?></p>
<?php if($r['receipts']):?><div class="cashbook-receipts"><span><?=e($bankLedgerText('Beleg'))?></span><?php foreach($r['receipts'] as $receipt):?><a href="<?=e(url(receiptPaymentContext($receipt['id'],$cashReceiptContext)+['return_cashbook'=>$r['transaction_id']]))?>"><?=e($receipt['number'])?></a><?php endforeach?></div><?php endif?>
<?php if((int)$r['internal_cents']>0):?><p class="cashbook-association"><?=e($bankLedgerText('Eigener Geldtransfer'))?></p><?php endif?>
<?php if((int)$r['excess_return_cents']>0):?><p class="cashbook-association"><?=e($bankLedgerText('Rückzahlung eines Überschusses'))?></p><?php endif?>
<?php if($r['reversal']||$r['reversed_on']):?><p><?=e($bankLedgerText('Gegenbuchung'))?></p><?php endif?>
<dl class="cashbook-entry-amounts"><dt><?=e($bankLedgerText($r['cents']<0?'Bargeldabgang':'Bargeldzugang'))?></dt><dd><?=e(euro(abs((int)$r['cents'])))?></dd><dt><?=e($bankLedgerText('Bestand nach diesem Umsatz'))?></dt><dd><?=e(euro((int)$r['balance']))?></dd>
<?php if(!$r['reversal']&&!$r['reversed_on']&&$r['remaining_cents']>0):?><dt><?=e($bankLedgerText('Noch zuzuordnen'))?></dt><dd><?=e(euro((int)$r['remaining_cents']))?></dd><?php endif?></dl>
<?php if($finance->canWrite()&&!$r['reversal']&&!$r['reversed_on']&&$r['remaining_cents']>0): ?>
<a class="btn btn-solid theme-primary" href="<?= e(url(bankTransactionContext($r['transaction_id'],$bankListContext)+['quick_match'=>1])) ?>"><?= $r['allocated_cents']?'Rest zuordnen':'Zuordnen' ?></a>
<?php endif ?>
<a class="btn btn-outline theme-secondary" data-cashbook-source href="<?=e(url(bankTransactionContext($r['transaction_id'],$bankListContext)))?>"><?=e($bankLedgerText('Zuordnung öffnen →'))?></a>
</article></li><?php endforeach?></ol><?php endif?>
<dl class="cashbook-page-carry"><dt><?=e($bankLedgerText('Bestand nach dieser Seite'))?></dt><dd data-cashbook-page-closing><?=e(euro($cashbook['page_closing']))?></dd><dt><?=e($bankLedgerText('Endbestand am {date}',['date'=>dateDe($bookTo)]))?></dt><dd><?=e(euro($cashbook['closing']))?></dd></dl>
<div class="book-actions"><form id="cash-export" method="post"><?=csrf().hidden('action','cash-export').hidden('account',$accountId).hidden('from',$bookFrom).hidden('to',$bookTo)?><button class="btn btn-outline theme-secondary"><?=icon('download')?> <?=e($bankLedgerText('Kassenbuch als CSV'))?></button></form></div>
<?php
$cashToday=\Kulturhus\Verein\Finance::today();
$cashDate=min($bookTo,$cashToday);
$cashAttempt=input($_POST,'action')==='close-cashbook' && input($_POST,'account')===$accountId;
// The catalogue already includes all closures for this account, newest first.
$cashLast=$cashbook['closures'][0]['closed_through']??null;
$cashFirst=$selectedAccount['opened_on'];
if($cashLast!==null)$cashFirst=max($cashFirst,(new \DateTimeImmutable($cashLast))->modify('+1 day')->format('Y-m-d'));
$cashClosed=$cashLast!==null&&$cashDate<=$cashLast;
if($finance->canWrite()):
 $ready=$finance->cashCloseChecks($accountId,$cashDate);
 if($ready): ?>
 <section class="card">
  <h3>Vor dem Kassenabschluss</h3>
  <p>Gesamter offener Zeitraum vom <?= e(dateDe($ready['from'])) ?> bis <?= e(dateDe($ready['to'])) ?>, einschließlich früherer Seiten.</p>
  <?php if($ready['pending']): ?>
   <p><strong><?= (int)$ready['pending'] ?> <?= $ready['pending']===1?'Umsatz ist':'Umsätze sind' ?> noch offen.</strong> Ordne zuerst alle Beträge zu.</p>
   <a class="btn btn-solid theme-primary" href="<?= e(url(bankTransactionContext($ready['next'],$bankListContext)+['quick_match'=>1])) ?>">Nächsten offenen Umsatz zuordnen</a>
  <?php else: ?><p>Alle Beträge sind zugeordnet. Zähle das Bargeld und vergleiche es mit dem Endbestand zum Abschlussdatum.</p><?php endif ?>
  <?php $postingChecks=$ready['checks'];require __DIR__.'/posting-checks.php'; ?>
 </section>
 <?php endif;endif ?>
<details class="cash-close" id="cash-close" <?= $cashAttempt||$cashClosed?'open':'' ?>>
<summary><?= e($bankLedgerText('Kassenabschluss')) ?></summary>
<?php if($cashClosed): ?>
<div data-cash-closed>
 <p role="status"><?= e($bankLedgerText('Dieser Kassenzeitraum ist abgeschlossen. Nur spätere Buchungen sind möglich.')) ?></p>
 <p><?= e($bankLedgerText('Für eine Korrektur ist eine spätere Gegenbuchung nötig.')) ?></p>
 <?php if($cashAttempt&&$finance->canWrite()): ?>
 <p><?= e($bankLedgerText('Abschließen bis')) ?> · <?= e(input($_POST,'through')) ?><br><?= e($bankLedgerText('Gezählter Bestand (EUR)')) ?> · <?= e(input($_POST,'counted')) ?></p>
 <?php endif ?>
 <?php if($cashFirst<=$cashToday): ?>
 <a class="btn btn-outline theme-secondary" href="<?= e(url(array_replace($bankListContext,['from'=>$cashFirst,'to'=>$cashToday,'cash_page'=>1]))) ?>#cashbook-period"><?= e($bankLedgerText('Offenen Zeitraum ab {date} anzeigen',['date'=>dateDe($cashFirst)])) ?></a>
 <?php endif ?>
</div>
<?php else: ?>
<p class="muted"><?= e($bankLedgerText('Zuerst alle Kassenumsätze zuordnen, dann den gezählten Bestand bestätigen. Nach dem Abschluss sind Buchungen und Zuordnungsänderungen bis einschließlich des Abschlussdatums gesperrt. Korrekturen erfolgen als spätere Gegenbuchung.')) ?></p>
<?php if($finance->canWrite()): ?>
<form method="post" class="filter-form" data-cash-count data-confirm="<?= e($bankLedgerText('Diesen Kassenzeitraum abschließen und gegen rückdatierte Änderungen sperren?')) ?>">
 <?= csrf().hidden('action','close-cashbook').hidden('account',$accountId) ?>
 <label><?= e($bankLedgerText('Abschließen bis')) ?><input class="form-control" type="date" name="through" required min="<?=e($cashFirst)?>" max="<?=e($cashToday)?>" value="<?= e($cashAttempt?input($_POST,'through'):$cashDate) ?>"></label>
 <label><?= e($bankLedgerText('Gezählter Bestand (EUR)')) ?><input class="form-control" name="counted" inputmode="decimal" required aria-describedby="cash-comparison" value="<?= e($cashAttempt?input($_POST,'counted'):'') ?>" placeholder="<?= e($bankLedgerText('Tatsächlich gezählten Betrag eingeben')) ?>"></label>
 <output id="cash-comparison" aria-live="polite" data-date="<?=e($bookTo)?>" data-balance="<?= (int)$cashbook['closing'] ?>"
     data-equal="<?=e($bankLedgerText('Der gezählte Betrag stimmt mit dem Kassenbuch überein.'))?>"
     data-short="<?=e($bankLedgerText('Es fehlen {amount}. Bitte noch einmal zählen und die Buchungen prüfen.'))?>"
     data-over="<?=e($bankLedgerText('Es sind {amount} zu viel in der Kasse. Bitte noch einmal zählen und die Buchungen prüfen.'))?>"
     data-other="<?=e($bankLedgerText('Für den Vergleich oben den Zeitraum bis zum Abschlussdatum anzeigen.'))?>"
     data-invalid="<?=e($bankLedgerText('Betrag mit höchstens zwei Nachkommastellen eingeben, zum Beispiel 25,50.'))?>"></output>
 <button class="btn btn-solid theme-primary"><?= e($bankLedgerText('Kasse abschließen')) ?></button>
</form>
<script defer src="bank-journal.js?v=3"></script>
<?php endif ?>
<?php endif ?>
<?php foreach($cashbook['closures'] as $closed): ?><p class="muted"><?= e($bankLedgerText('Abgeschlossen bis {date} · {amount}',['date'=>dateDe($closed['closed_through']),'amount'=>euro((int)$closed['balance_cents'])])) ?></p><?php endforeach ?></details>
<?php endif?>
</section>
