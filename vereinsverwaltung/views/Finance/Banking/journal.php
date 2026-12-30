<?php declare(strict_types=1);
$journalLabel=static function(string $state):string{return ['open'=>'Ohne Zuordnung','partial'=>'Teilweise','assigned'=>'Zugeordnet','reversal'=>'Gegenbuchung'][$state]??'Ohne Zuordnung';};
$journalAction=static function(string $state):string{return ['open'=>'Zuordnung prüfen →','partial'=>'Zuordnung vervollständigen →','assigned'=>'Zuordnung öffnen →','reversal'=>'Gegenbuchung öffnen →'][$state]??'Umsatz öffnen →';};
?>
<div class="bank-journal" id="bank-journal" data-bank-journal data-bank-journal-paged>
 <p class="bank-journal-hint" data-bank-allocation-help><?= e($bankLedgerText('Der Status zeigt die Zuordnung des vorhandenen Geldumsatzes. Er ist kein Rechnungsstatus.')) ?></p>
 <div class="bank-journal-intro">
  <div><h3><?= e($bankLedgerText('Umsätze')) ?></h3></div>
  <p data-bank-journal-count role="status"><?= e($bankLedgerText('{shown} von {total} Umsätzen angezeigt',['shown'=>count($journal),'total'=>(int)($bankCatalogue['total']??0)])) ?></p>
 </div>
 <?php if($journalError!==''): ?><p class="error" role="alert"><?= e($bankLedgerText($journalError)) ?> <?= e($bankLedgerText('Bitte die Filter korrigieren.')) ?> <a href="<?= e(url($bankRoute)) ?>"><?= e($bankLedgerText('Zurück zu allen Konten und Umsätzen')) ?></a></p><?php else: ?>
 <p><?= e($bankLedgerText('Die Statuszahlen beziehen sich auf alle Treffer Ihrer Konto-, Such- und Zeitraumwahl.')) ?></p><div class="bank-journal-summary" aria-label="<?= e($bankLedgerText('Übersicht der Zuordnungen')) ?>">
  <a href="<?= e(url(array_replace($bankListContext,['bank_page'=>1,'assignment'=>'open'])).'#bank-journal') ?>"><strong><?= $journalCounts['open'] ?></strong><span><?= e($bankLedgerText('Ohne Zuordnung')) ?></span><small><?= e($bankLedgerText('Zuordnung prüfen')) ?></small></a>
  <a href="<?= e(url(array_replace($bankListContext,['bank_page'=>1,'assignment'=>'partial'])).'#bank-journal') ?>"><strong><?= $journalCounts['partial'] ?></strong><span><?= e($bankLedgerText('Teilweise')) ?></span><small><?= e($bankLedgerText($bankViewWritable?'Zuordnung vervollständigen':'Zuordnung prüfen')) ?></small></a>
  <a href="<?= e(url(array_replace($bankListContext,['bank_page'=>1,'assignment'=>'assigned'])).'#bank-journal') ?>"><strong><?= $journalCounts['assigned'] ?></strong><span><?= e($bankLedgerText('Zugeordnet')) ?></span><small><?= e($bankLedgerText('Vollständig erfasst')) ?></small></a>
  <a href="<?= e(url(array_replace($bankListContext,['bank_page'=>1,'assignment'=>'reversal'])).'#bank-journal') ?>"><strong><?= $journalCounts['reversal'] ?></strong><span><?= e($bankLedgerText('Gegenbuchungen')) ?></span><small><?= e($bankLedgerText('Korrekturen anzeigen')) ?></small></a>
 </div><?php endif ?>
 <form method="get" class="book-filter" data-bank-journal-filter<?= $reviewAccounts!==null?' action="#bank-journal"':'' ?>>
  <?php foreach($bankRoute as $key=>$value)echo hidden($key,$value); ?>
  <?php if($reviewAccounts===null):echo hidden('account',$accountId);else: ?>
  <label>Konten und Kassen<select class="form-control" name="account"><option value="">Alle Konten</option>
  <?php foreach($reviewAccounts as $id=>$a):?><option value="<?=e($id)?>" <?=(string)$id===$accountId?'selected':''?>><?=e($a)?></option><?php endforeach ?>
  </select></label>
  <?php endif ?>
  <label><?= e($bankLedgerText('Umsätze suchen')) ?><input class="form-control" type="search" name="bank_q" data-bank-journal-search value="<?= e($journalQuery) ?>" placeholder="<?= e($bankLedgerText('Name oder Verwendungszweck')) ?>" autocomplete="off"></label>
  <label><?= e($bankLedgerText('Status')) ?><select class="form-control" name="assignment" data-bank-journal-status><?php foreach([''=>'Alle Umsätze','pending'=>'Offen und teilweise · noch zuzuordnen','open'=>'Offen · ohne Zuordnung','partial'=>'Teilweise zugeordnet','assigned'=>'Vollständig zugeordnet','reversal'=>'Gegenbuchungen'] as $k=>$label): ?><option value="<?= e($k) ?>" <?= $journalStatus===$k?'selected':'' ?>><?= e($bankLedgerText($label)) ?></option><?php endforeach ?></select></label>
  <label><?= e($bankLedgerText('Buchungsdatum von')) ?><input class="form-control" type="date" name="bank_from" value="<?= e(input($_GET,'bank_from')) ?>"></label>
  <label><?= e($bankLedgerText('Buchungsdatum bis')) ?><input class="form-control" type="date" name="bank_to" value="<?= e(input($_GET,'bank_to')) ?>"></label>
  <label><?= e($bankLedgerText('Zahlungsrichtung')) ?><select class="form-control" name="bank_direction"><?php foreach([''=>'Alle Richtungen','income'=>'Eingang','expense'=>'Ausgang'] as $key=>$label): ?><option value="<?= e($key) ?>" <?= input($_GET,'bank_direction')===$key?'selected':'' ?>><?= e($bankLedgerText($label)) ?></option><?php endforeach ?></select></label>
  <label><?= e($bankLedgerText('Genauer Umsatzbetrag (EUR)')) ?><input class="form-control" name="bank_amount" inputmode="decimal" value="<?= e(input($_GET,'bank_amount')) ?>"></label>
  <button class="btn btn-outline theme-secondary secondary" data-bank-journal-submit><?= e($bankLedgerText('Filter anwenden')) ?></button>
  <?php if($journalStatus!==''||$journalQuery!==''||input($_GET,'bank_from')!==''||input($_GET,'bank_to')!==''||input($_GET,'bank_direction')!==''||input($_GET,'bank_amount')!==''): ?> <a href="<?= e(url($bankRoute+['account'=>$accountId]).($reviewAccounts!==null?'#bank-journal':'')) ?>"><?= e($bankLedgerText('Filter zurücksetzen')) ?></a><?php endif ?>
 </form>
<?php if(!$journal): ?><p class="empty-state bank-journal-hint" role="status" data-bank-journal-empty><?php if($journalError!==''): ?><?= e($bankLedgerText('Die Suche wurde nicht ausgeführt. Filter korrigieren und erneut suchen.')) ?><?php elseif($journalStatus!==''||$journalQuery!==''||input($_GET,'bank_from')!==''||input($_GET,'bank_to')!==''||input($_GET,'bank_direction')!==''||input($_GET,'bank_amount')!==''): ?><?= e($bankLedgerText('Keine Umsätze für diese Filter gefunden. Suche oder Zuordnungsfilter ändern oder die Filter zurücksetzen.')) ?><?php else: ?><?= e($bankLedgerText('Noch keine dokumentierten Umsätze vorhanden.')) ?><?php if($bankViewWritable): ?> <?= e($bankLedgerText('Über „+ Kontotransaktion“ eine Zahlung erfassen.')) ?><?php endif ?><?php endif ?></p><?php endif ?>
 <?php if($journal):?> <div class="table-scroll" tabindex="0" role="region" aria-label="<?= e($bankLedgerText('Kontoumsätze')) ?>"><table class="table bank-journal-table"><thead><tr><th><?= e($bankLedgerText('Konto')) ?></th><th><?= e($bankLedgerText('Status')) ?></th><th><?= e($bankLedgerText('Datum')) ?></th><th><?= e($bankLedgerText('Name')) ?></th><th><?= e($bankLedgerText('Zweck')) ?></th><th><?= e($bankLedgerText('Betrag')) ?></th></tr></thead><tbody data-bank-journal-list>
 <?php $journalCanWrite=$bankViewWritable;$withdrawals=$journalCanWrite?$finance->journalWithdrawals($journal,$accountRows):[];foreach($journal as $r): $state=\Kulturhus\Native\Treasury\Journal::state($r); ?>
  <tr data-bank-journal-row data-bank-transaction="<?= e($r['transaction_id']) ?>" data-assignment="<?= e($state) ?>">
   <td data-label="<?= e($bankLedgerText('Konto')) ?>"><?= e($r['account_name']) ?></td>
   <td data-label="<?= e($bankLedgerText('Status')) ?>"><span class="status <?= in_array($state,['assigned','reversal'],true)?'aktiv':'' ?>"><?= e($bankLedgerText($journalLabel($state))) ?></span><small class="journal-status-detail"><?= e($bankLedgerText(match($state){'open'=>'Noch keine Zuordnung','partial'=>'Nicht vollständig zugeordnet','assigned'=>'Vollständig zugeordnet','reversal'=>$r['reversal']?'Ausgeglichen · nichts zuzuordnen':'Storniert · nichts zuzuordnen'})) ?></small><?php if(($r['source']??'')==='bank_partial_reconciled'):?><small class="journal-status-detail" data-bank-proof-partial><?=e($bankProofText('Banknachweis teilweise'))?> · <?=e(euro((int)$r['bank_proved_cents']))?> / <?=e(euro(abs((int)$r['cents'])))?></small><?php endif ?></td>
   <td data-label="<?= e($bankLedgerText('Datum')) ?>"><?= e(dateDe($r['day'])) ?></td>
   <td data-label="<?= e($bankLedgerText('Name')) ?>"><?= e($r['counterparty']) ?></td>
   <td data-label="<?= e($bankLedgerText('Zweck')) ?>"><?php if($reviewAccounts!==null):$detail($r);else: ?><a href="<?= e(url($bankListContext+['transaction'=>$r['transaction_id']])) ?>"><?= e($r['description']) ?></a><small class="journal-row-action"><?php if($state==='open'&&isset($withdrawals[$r['transaction_id']])): ?>
   <a class="btn btn-solid theme-primary" href="<?= e(url(['view'=>'finance','tab'=>'bank','cash_settle'=>1,'withdrawal'=>$r['transaction_id']])) ?>">Bargeld aufteilen</a>
   <?php endif; if(in_array($state,['open','partial'],true)&&$journalCanWrite): ?><a class="btn btn-outline theme-secondary" href="<?= e(url($bankListContext+['transaction'=>$r['transaction_id'],'quick_match'=>1])) ?>"><?= $state==='partial'?'Rest zuordnen':'Zuordnen' ?></a><?php else: ?><a href="<?= e(url($bankListContext+['transaction'=>$r['transaction_id']])) ?>"><?= e($bankLedgerText($journalAction($state))) ?></a><?php endif ?></small><?php endif ?></td>
   <td data-label="<?= e($bankLedgerText('Betrag')) ?>" class="amount <?= $r['cents']<0?'negative':'positive' ?>"><strong data-bank-transaction-amount><?= e(($r['cents']>0?'+':'').euro((int)$r['cents'])) ?></strong><small class="bank-transaction-direction"><?= e($bankLedgerText($r['cents']<0?'Ausgang':'Eingang')) ?></small><?php if($r['remaining_cents']>0&&!$r['reversal']&&!$r['reversed_on']): ?><small class="remaining-note"><?= e($bankLedgerText('Noch zuzuordnen')) ?> <?= e(euro($r['remaining_cents'])) ?></small><?php endif ?></td>
  </tr>
 <?php endforeach ?>

 </tbody></table></div><?php endif?>
<?php $catalogue=$bankCatalogue;$catalogueContext=$bankListContext;$cataloguePageKey='bank_page';$catalogueLabel=$bankLedgerText('Umsatzseiten');$catalogueText=$bankLedgerText;require __DIR__.'/catalogue-pager.php'; ?>
</div>
