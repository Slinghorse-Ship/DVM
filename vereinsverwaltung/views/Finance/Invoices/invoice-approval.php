<?php declare(strict_types=1);
use Kulturhus\Verein\FinancePaymentAuthority;
use Kulturhus\Native\Language\InvoiceReviewMessages;
$invoiceReviewMessages??=isset($nativeAccess)?(new \Kulturhus\Native\Language\Catalog($db,$nativeAccess))->messages():[];
$approvalText=static fn(string$text,array$values=[]):string=>InvoiceReviewMessages::text($text,$invoiceReviewMessages,$values);
$approvalService=new \Kulturhus\Verein\InvoiceApprovals($db,(string)$_SESSION['actor']);$approval=$receiptReview??$approvalService->state($r['id']);
$approvalSupplier=($receiptIsCredit??false)?null:($supplierLink??null);$approvalBank=($receiptIsCredit??false)?[]:($supplierBank??[]);$approvalCreditText=static fn(string$text):string=>\Kulturhus\Native\Language\TransferMessages::text($text,$transferMessages??[]);
$approvalDraft=in_array(input($_POST,'action'),['invoice-approve','invoice-approval-clarify','invoice-approval-withdraw'],true)&&input($_POST,'entry')===$r['id'];
$approvalAction=$approvalDraft?input($_POST,'action'):'';$approvalClarifyDraft=$approvalAction==='invoice-approval-clarify';$approvalWithdrawDraft=$approvalAction==='invoice-approval-withdraw';$approvalRecipient=$approvalSupplier['supplier_name']??$r['counterparty'];
$approvalFresh=$approvalDraft&&input($_POST,'approval_review_active')==='1';$approvalFirst=($invoiceReviewResult??[])['first']??null;
$approvalConflict=$approvalDraft&&(input($_POST,'snapshot_hash')!==$approval['hash']||input($_POST,'decision_id')!==$approval['decision_id']);
$approvalAvailable=match($approvalAction){'invoice-approve'=>$approval['can_approve'],'invoice-approval-clarify'=>$approval['can_withdraw'],'invoice-approval-withdraw'=>$approval['can_withdraw']&&($approval['last']['decision']??'')==='approved',default=>false};
$approvalRecovery=$approvalDraft&&($approvalConflict||!$approvalAvailable||($approvalFirst!==null&&!($invoiceReviewResult['active']??false)));
$approvalMarkers=hidden('entry',$r['id']).hidden('snapshot_hash',$approvalDraft?input($_POST,'snapshot_hash'):$approval['hash']).hidden('decision_id',$approvalDraft?input($_POST,'decision_id'):$approval['decision_id']).($approvalFresh?hidden('approval_review_active','1'):'');
$approvalKey=static fn(string$action):string=>$approvalAction===$action?input($_POST,'request_key'):bin2hex(random_bytes(16));
$approvalReadButton=static function()use($approvalText):void{?><button type="submit" class="btn btn-outline theme-secondary invoice-review-read" name="approval_read" value="1" formnovalidate><?=e($approvalText('Gespeicherten Prüfschritt lesen'))?></button><?php };
$approvalStatuses=['pending'=>'Noch nicht freigegeben','approved'=>'Freigegeben','changed'=>'Erneut prüfen','clarified'=>'Zur Klärung zurückgestellt','withdrawn'=>'Freigabe zurückgenommen','paid'=>'Bereits bezahlt','closed'=>'Abgeschlossen – keine Zahlungsfreigabe'];
?>
<?php
$chosenExpense=null;$bookedDebit=null;
if(!isset($_GET['match_draft'])&&!$approvalDraft&&!isset($_GET['transfer_new'])&&empty($transferRoute)){
 $bookedDebit=$finance->recordedDebit($r,input($_GET,'candidate'));
 if($bookedDebit)$chosenExpense=$bookedDebit;
}
if(!$bookedDebit&&input($_GET,'candidate')!==''&&$r['status']==='open'&&$r['remaining_cents']>0&&!isset($_GET['match_draft'])){
 try{
  $source=$finance->transactionDetail(input($_GET,'candidate'));
  if($source['cents']<0&&!$source['reversal_of']&&!$source['reversed_on']&&$source['remaining_cents']>0)$chosenExpense=$source;
 }catch(DomainException){}
}
?>
<section class="card" id="invoice-approval"><h2><?=e($approvalText($chosenExpense?'Beleg zur vorhandenen Zahlung':($approval['status']==='paid'?'Zahlung und Belege':'Rechnung prüfen')))?></h2>
<?php if($bookedDebit):
$activeClaim=isset($reimbursement)&&$reimbursement['state']!=='cancelled'?$reimbursement:null;
$matchesClaim=!$activeClaim||($activeClaim['amount_cents']==$r['amount_cents']&&mb_strtolower(trim($activeClaim['contact_name']))===mb_strtolower(trim($bookedDebit['counterparty'])));
?>
<p><strong><?= e(euro(abs((int)$bookedDebit['cents'])).' · '.$bookedDebit['counterparty']) ?></strong>
<br><?= e(dateDe($bookedDebit['booked_on']).' · '.$bookedDebit['account_name']) ?></p>
<?php if(input($_POST,'booked_debit')==='1'&&!empty($error)): ?><p class="error" role="alert"><?=e($approvalText('Zuordnung fehlgeschlagen.'))?> <?= e($error) ?></p><?php endif ?>
<?php if(!$finance->canWrite()): ?><p><?=e($approvalText('Für die Zuordnung fehlen dir die Schreibrechte.'))?></p>
<?php elseif(!$matchesClaim): ?><p class="notice"><?=e($approvalText('Der Empfänger oder Betrag passt nicht zur privaten Erstattung.'))?> <a href="#reimbursement"><?=e($approvalText('Erstattung prüfen'))?></a>.</p>
<?php elseif($activeClaim&&!$approvalService->canApprove()): ?><p><?=e($approvalText('Für die Erstattung ist die Berechtigung der Kassenführung oder des Vorstands erforderlich.'))?></p>
<?php else: ?>
<p><?=e($approvalText('Schon abgebucht. Die Zuordnung verändert den Buchsaldo nicht und löst keine Zahlung aus.'))?></p>
<form method="post"><?= csrf().hidden('action','allocate').hidden('booked_debit','1').hidden('entry_id',$r['id']).hidden('entry_version',$r['version']).hidden('transaction_id',$bookedDebit['id']).hidden('transaction_version',$bookedDebit['version']).hidden('claim_id',$activeClaim['id']??'').hidden('claim_version',$activeClaim['version']??0).hidden('request_key',bin2hex(random_bytes(16))) ?>
<button class="btn btn-solid theme-primary"><?=e($approvalText($activeClaim?'Vorhandene Zahlung zuordnen und Erstattung abschließen':'Vorhandene Zahlung zuordnen'))?></button></form>
<?php endif ?>
<a href="<?= e(url(bankTransactionContext($bookedDebit['id'],$_GET))) ?>"><?=e($approvalText('Zum Bankumsatz'))?></a>
<?php require __DIR__.'/expense-evidence.php'; ?>
</section><?php return;elseif($chosenExpense): ?>
<div class="notice"><strong><?=e($approvalText('Schon abgebucht'))?> · <?= e(euro(abs((int)$chosenExpense['cents']))) ?></strong>
<p><?= e(dateDe($chosenExpense['booked_on']).' · '.$chosenExpense['counterparty'].' · '.$chosenExpense['account_name']) ?></p>
<?php if($approval['status']!=='approved'): ?>
<p><?=e($approvalText('1. Rechnung mit der Abbuchung vergleichen und freigeben. 2. Den Beleg mit dieser Abbuchung verbinden. Es wird nichts überwiesen.'))?></p>
<?php elseif($chosenExpense['remaining_cents']===$r['remaining_cents']&&$finance->canWrite()): ?>
<form method="post"><?= csrf().hidden('action','allocate').hidden('entry_id',$r['id']).hidden('entry_version',$r['version']).hidden('transaction_id',$chosenExpense['id']).hidden('transaction_version',$chosenExpense['version']).hidden('amount',\Kulturhus\Verein\Finance::decimal((int)$r['remaining_cents'])).hidden('return_to','entry').hidden('request_key',bin2hex(random_bytes(16))) ?>
<button class="btn btn-solid theme-primary"><?=e($approvalText('{amount} diesem Beleg zuordnen',['amount'=>euro((int)$r['remaining_cents'])]))?></button>
<p><?=e($approvalText('Der Buchsaldo bleibt gleich.'))?></p></form>
<?php elseif($finance->canWrite()): ?>
<p><?=e($approvalText('Der Betrag der Abbuchung weicht vom offenen Rechnungsbetrag ab. Ordnen Sie nur den Anteil für diese Rechnung zu.'))?></p>
<a class="btn btn-outline theme-secondary" data-match-selected href="<?=e(url(receiptPaymentContext($r['id'],$_GET)))?>#invoice-payment"><?=e($approvalText('Teilbetrag zuordnen'))?></a>
<?php endif ?>
</div>
<?php endif ?><p class="invoice-approval-status"><strong><?=e($approvalText($approvalStatuses[$approval['status']]))?></strong></p>
<?php if(!$chosenExpense&&!$approvalRecovery&&!($receiptIsCredit??false)&&$approval['can_approve']&&!in_array($approval['status'],['approved','paid','closed'],true)):?>
<p><?=e($approvalText('Vergleichen Sie Firma, Rechnungsnummer, Betrag und Bankverbindung mit dem Original. Die Freigabe bestätigt die Prüfung und überweist kein Geld.'))?></p>
<?php endif?>
<?php if($approvalRecovery):?>
<section class="invoice-review-recovery" data-invoice-review-recovery><h3><?=e($approvalText('Prüfschritt fortsetzen'))?></h3>
<p><?=e($approvalText('Die Angaben dieses Formulars bleiben erhalten. Den gespeicherten früheren Ausgang und den aktuellen Rechnungsstand getrennt prüfen. Lesen und Neuprüfen speichern keine Entscheidung und lösen keine Zahlung aus.'))?></p>
<?php if($approvalFirst):$firstClarified=$approvalFirst['decision']==='withdrawn'&&str_starts_with($approvalFirst['reason'],'[Klärung]');$firstLabel=$approvalFirst['decision']==='approved'?'Freigegeben':($firstClarified?'Zur Klärung zurückgestellt':'Zurückgenommen');$firstReason=$firstClarified?substr($approvalFirst['reason'],strlen('[Klärung] ')):$approvalFirst['reason']; ?>
<div class="invoice-review-earlier" data-invoice-review-earlier><h4><?=e($approvalText('Früher gespeicherter Ausgang'))?></h4><p><strong><?=e($approvalText($firstLabel))?></strong> · <?=e(dateDe(substr(localDateTime($approvalFirst['created_at']),0,10)).' · '.timeDe($approvalFirst['created_at']))?></p><?php if($firstReason!==''):?><p><?=e($firstReason)?></p><?php endif?><p><?=e($approvalText('Diese frühere Entscheidung bestätigt nicht automatisch neue oder geänderte Angaben dieses Formulars.'))?></p></div>
<?php endif?>
<form method="post" class="invoice-review-recovery-form"><?=csrf().hidden('action',$approvalAction).$approvalMarkers.hidden('request_key',input($_POST,'request_key')).hidden('reviewed',input($_POST,'reviewed'))?>
<p><strong><?=e($approvalText('Ursprünglicher Prüfschritt:'))?></strong> <?=e($approvalText(['invoice-approve'=>'Rechnung freigeben','invoice-approval-clarify'=>'Rückfrage zurückstellen','invoice-approval-withdraw'=>'Freigabe zurücknehmen'][$approvalAction]))?></p>
<?php if($approvalClarifyDraft||$approvalWithdrawDraft):?><label><?=e($approvalText('Angaben aus diesem Formular'))?><textarea class="form-control" name="reason" rows="4" maxlength="1000" <?= !$approvalService->canApprove()?'readonly':''?>><?=e(input($_POST,'reason'))?></textarea></label><?php endif?>
<div class="invoice-review-recovery-actions"><?php $approvalReadButton();if($approvalService->canApprove()):?>
<?php if($approvalFirst&&$approvalAvailable):?><button type="submit" class="btn btn-outline theme-secondary" name="approval_new" value="1" formnovalidate><?=e($approvalText('Neuen Prüfschritt mit aktuellen Originalen beginnen'))?></button>
<?php elseif(!$approvalFirst):?><button type="submit" class="btn btn-outline theme-secondary" name="approval_review" value="1" formnovalidate><?=e($approvalText('Aktuelle Originale neu prüfen'))?></button><?php endif?>
<?php endif?></div></form></section>
<?php endif?>
<?php require __DIR__.'/expense-evidence.php'; ?>
<?php if($approval['status']==='paid'):?><p><?=e($approvalText('Die Zahlung ist bereits erfasst. Bitte nicht erneut überweisen.'))?></p><?php elseif($approval['status']!=='closed'):?>
<dl class="data-list invoice-approval-summary"><dt><?=e($approvalText('Empfänger'))?></dt><dd><?=e($approvalRecipient!==''?$approvalRecipient:'–')?></dd><dt>IBAN</dt><dd><?=e(($receiptIsCredit??false)?$approvalCreditText('Die gespeicherte Bankverbindung des ursprünglichen Käufers wird im Zahlungsauftrag geschützt geprüft.'):(($approvalBank['iban']??'')!==''?$approvalBank['iban']:$approvalText('Nicht hinterlegt – am Original prüfen')))?></dd><dt><?=e($approvalText('Gesamtbetrag'))?></dt><dd><?=e(euro((int)$r['amount_cents']))?></dd></dl>
<?php if($approval['payment_state']==='partial'):?><p><?=e($approvalText('Bei einer Teilzahlung nur den Restbetrag prüfen.'))?></p><?php endif?>
<?php if(!$approval['can_approve']&&$approval['status']!=='approved'):?><p class="notice"><?=e($approvalText('Du kannst den Originalbeleg und diese Angaben hier prüfen. Freigeben darf der Kassenwart oder eine dafür berechtigte Person.'))?></p><?php endif?>
<?php if(!$approvalRecovery):?>
<?php if($approval['can_approve']&&($approval['status']!=='approved'||($approvalFresh&&$approvalAction==='invoice-approve'))):?>
<form method="post" class="invoice-approval-form"><?=csrf().hidden('action','invoice-approve').$approvalMarkers.hidden('request_key',$approvalKey('invoice-approve'))?><fieldset class="invoice-approval-decision"><legend><?=e($approvalText('Prüfung bestätigen'))?></legend><label class="invoice-approval-choice"><input class="check" type="checkbox" name="reviewed" value="1" required><span><strong><?=e($approvalText('Originalrechnung geprüft'))?></strong><small><?=e($approvalText('Empfänger, IBAN und Betrag stimmen'))?><?php if(!empty($reimbursement)&&!in_array($reimbursement['state'],['cancelled','waived'],true)&&!($receiptIsCredit??false)):?> · <?=e($approvalText('private Erstattung eingeschlossen'))?><?php endif?>.</small></span></label></fieldset><button class="btn btn-solid theme-primary invoice-approval-submit"><?= $chosenExpense?'Rechnung geprüft · weiter zur Zuordnung':e($approvalText('Rechnung freigeben')) ?></button><?php $approvalReadButton();?></form>
<?php endif?>
<?php if(($approval['can_approve']&&$approval['status']!=='approved')||($approvalFresh&&$approvalClarifyDraft&&$approval['can_withdraw'])):?>
<details class="invoice-approval-clarify" <?=$approvalClarifyDraft?'open':''?>><summary><?=e($approvalText('Angabe stimmt nicht'))?></summary><form method="post" class="invoice-approval-form"><?=csrf().hidden('action','invoice-approval-clarify').$approvalMarkers.hidden('request_key',$approvalKey('invoice-approval-clarify'))?><label><?=e($approvalText('Was muss geklärt werden?'))?><textarea class="form-control" name="reason" required maxlength="1000" rows="3" placeholder="<?=e($approvalText('Betrag, Empfänger oder IBAN'))?>"><?=e($approvalClarifyDraft?input($_POST,'reason'):'')?></textarea></label><button type="submit" class="btn btn-outline theme-secondary secondary"><?=e($approvalText('Zurückstellen'))?></button><?php $approvalReadButton();?></form></details>
<?php endif?>
<?php endif?>
<?php if(!$chosenExpense&&$approval['status']==='approved'):?><div class="invoice-approval-next"><strong><?=e($approvalText('Freigegeben'))?></strong><p><?=e($approvalText('Gehen Sie zum Zahlungsstatus. Prüfen Sie vor jeder Überweisung, ob die Rechnung bereits bezahlt wurde.'))?></p>
<a class="btn btn-outline theme-secondary" href="#invoice-transfer"><?=e($approvalText('Zum Zahlungsstatus'))?></a>
<?php if($finance->canWrite()):?><details class="invoice-payment-alternatives"><summary><?=e($approvalText('Andere Zahlungsart'))?></summary><div class="actions"><a class="btn btn-outline theme-secondary button secondary" href="<?=e(url(receiptPaymentContext($r['id'],$_GET)))?>#invoice-payment"><?=e($approvalText('Umsatz zuordnen'))?></a><a class="btn btn-outline theme-secondary button secondary" href="<?=e(url(array_replace(receiptPaymentContext($r['id'],$_GET,false),['manual_payment'=>1])))?>#manual-payment"><?=e($approvalText('Zahlung suchen oder fehlenden Umsatz buchen'))?></a></div></details><?php endif?></div><?php endif?>
<?php if(!$approvalRecovery&&$approval['can_withdraw']&&$approval['last']&&$approval['last']['decision']==='approved'):?>
<details <?=$approvalWithdrawDraft?'open':''?>><summary><?=e($approvalText('Freigabe zurücknehmen'))?></summary><form method="post" class="invoice-approval-form"><?=csrf().hidden('action','invoice-approval-withdraw').$approvalMarkers.hidden('request_key',$approvalKey('invoice-approval-withdraw'))?><label><?=e($approvalText('Grund'))?><input class="form-control" name="reason" required maxlength="1000" value="<?=e($approvalWithdrawDraft?input($_POST,'reason'):'')?>"></label><button class="btn btn-outline theme-secondary secondary"><?=e($approvalText('Freigabe mit Grund zurücknehmen'))?></button><?php $approvalReadButton();?></form></details>
<?php endif;endif?>
<?php $approvalHistory=($deferReceiptTransfer??false) && $approval['last']===null ? [] : $approvalService->displayHistory($r['id']);if($approvalHistory):?>
<details><summary><?=e($approvalText('Freigabeverlauf · {count} Entscheidungen',['count'=>count($approvalHistory)]))?></summary><p><?=e($approvalText('Vorherige Entscheidungen bleiben erhalten. Der Export „Belegpaket“ enthält die Prüfstände und zugehörigen verfügbaren Dateifassungen.'))?></p><ul>
<?php foreach($approvalHistory as$decision):$authority=json_decode($decision['office_evidence'],true);$clarification=$decision['decision']==='withdrawn'&&str_starts_with($decision['reason'],'[Klärung]');?><li><strong><?=e($approvalText($decision['decision']==='approved'?'Freigegeben':($clarification?'Zur Klärung zurückgestellt':'Zurückgenommen')))?></strong> · <?=e(dateDe(substr(localDateTime($decision['created_at']),0,10)).' · '.timeDe($decision['created_at']).' '.$approvalText('Uhr'))?> · <?=e($authority['actor_name']??$decision['actor_id'])?> · <?=e(FinancePaymentAuthority::label(is_array($authority)?$authority:[]))?><?php if($decision['reason']!==''):?><p><?=e($clarification?substr($decision['reason'],strlen('[Klärung] ')):$decision['reason'])?></p><?php endif?><details><summary><?=e($approvalText('Geprüften Stand anzeigen'))?></summary><p><?=e($approvalText('Entscheidung {number}',['number'=>(int)$decision['id']]))?> · <?=e($approvalText('Prüfsumme'))?> <code class="doc-hash" style="overflow-wrap:anywhere"><?=e($decision['snapshot_hash'])?></code></p><p><?=e(euro((int)$decision['amount_cents']))?> · <?=e($approvalText('{count} Dateifassungen.',['count'=>(int)$decision['document_count']]))?></p></details></li><?php endforeach?>
</ul></details><?php endif?></section>
