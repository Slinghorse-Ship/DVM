<?php declare(strict_types=1);
use Kulturhus\Verein\Finance;
$incoming=$t['cents']>0;
$rest=(int)$t['remaining_cents'];
$full=bankTransactionContext($t['id'],$_GET);
$quick=$full+['quick_match'=>1];
$sourceFields=static fn(string $action)=>csrf().hidden('action',$action).hidden('transaction_id',$t['id'])
    .hidden('transaction_version',$t['version']).hidden('amount',Finance::decimal($rest)).hidden('request_key',bin2hex(random_bytes(16)));
?>
<link rel="stylesheet" href="quick-match.css">
<section class="content quick-match">
 <a href="<?= e(url($bankContext)) ?>">← Zurück zur Übersicht</a>
 <h1>Umsatz zuordnen</h1>
 <section class="card qm-source">
  <small><?= e($t['account_name'].' · '.dateDe($t['booked_on'])) ?></small>
  <h2><?= e($t['counterparty']?:($incoming?'Geldeingang':'Geldausgang')) ?></h2>
  <strong class="<?= $incoming?'positive':'negative' ?>"><?= e(($incoming?'+':'').euro((int)$t['cents'])) ?></strong>
  <p><?= e($t['description']) ?></p>
  <?php if($t['allocated_cents']): ?><p>Bereits zugeordnet <?= e(euro((int)$t['allocated_cents'])) ?> · <strong>Noch offen <?= e(euro($rest)) ?></strong></p><?php endif ?>
 </section>
 <?php try{
 $finance->checkQuickSource($t);
 $atm=$t['account_kind']==='offline'&&isset($finance->cashBankChoices()[$incoming?'deposit':'withdrawal'][$t['id']]);
 if($atm): ?>
  <section class="card">
   <h2><?= $incoming?'Bargeld eingezahlt':'Bargeld abgehoben' ?></h2>
   <p>Geld zwischen Bank und Kasse zählt als Umbuchung. Nur die einzelnen Einnahmen oder Ausgaben gehören zum Veranstaltungsergebnis.</p>
   <a class="btn btn-solid theme-primary" href="<?= e(url(['view'=>'finance','tab'=>'bank','cash_settle'=>1,($incoming?'deposit':'withdrawal')=>$t['id']])) ?>"><?= $incoming?'Als Rückgeld einer Veranstaltung auswählen':'Ausgaben und Rückgeld erfassen' ?></a>
   <p>Nur Geld zwischen eigenen Konten bewegt?</p>
   <a class="btn btn-outline theme-secondary" href="<?= e(url($full)) ?>#own-movement">Umbuchung prüfen</a>
  </section>
 <?php else:
 $choices=$incoming?$finance->duesPayers():[];
 $offer=null;$state=null;$count=0;
 if($choices){
    $hint=$finance->duesHints($t,$choices);
    $matches=array_filter($hint['names'],static fn($n)=>$n['score']>=5);
    if(count($matches)===1&&!$hint['multiple']&&!$t['allocated_cents']){
        $key=array_key_first($matches);$payer=$choices[$key];
        $state=$finance->memberPaymentStates([$payer['id']],(int)$hint['year'])[$payer['id']]['state']??null;
        if($matches[$key]['score']===7&&in_array($state,['open','unknown'],true))$offer=$key;
    }
 }
 $catalog=$finance->paymentCandidatesPage($t['id']);
 $previous=$finance->recurringPosting($t);
 $options=[];
 foreach($catalog['rows'] as $candidate){
    if((int)$candidate['remaining_cents']!==$rest)break;
    if(in_array($candidate['kind'],['income','expense'],true))$options[]=$candidate;
 }
 ?>
 <p>Prüfe Name, Datum und Betrag. Die Zuordnung löst keine Zahlung aus.</p>
 <?php if($offer!==null): ?>
  <form method="post" class="card" action="<?= e(url($quick)) ?>">
   <?= $sourceFields('quick-dues').hidden('payer_choice',$offer).hidden('dues_year',$hint['year']) ?>
   <small>Name und Betrag passen</small>
   <h2><?= $payer['family_id']?'Familienbeitrag':'Einzelbeitrag' ?> <?= e($hint['year']) ?> · <?= e(euro($rest)) ?></h2>
   <p><?= e($payer['name'].($payer['family_id']?' · Familie '.$payer['family_name']:'')) ?></p>
   <p><?= $hint['explicit']?'Jahr laut Verwendungszweck.':'Jahr aus dem Buchungsdatum. Bitte prüfen.' ?> Mitgliedsbeitrag ohne Gegenleistung im ideellen Bereich.</p>
   <button class="btn btn-solid theme-primary" name="accept" value="1">Als Beitrag <?= e($hint['year']) ?> zuordnen</button>
  </form>
 <?php elseif($state==='paid'||$state==='partial'): ?>
  <p class="notice"><?= e($payer['name'].' · '.$hint['year']) ?> ist <?= $state==='paid'?'bereits bezahlt':'teilweise bezahlt' ?>. Bitte Jahr und Restbetrag prüfen.</p>
 <?php endif ?>
 <?php if($options): ?>
  <h2>Belege mit passendem Restbetrag</h2>
  <?php foreach($options as $candidate):$posting=$finance->matchPosting($candidate);
     $receipt=url(['view'=>'finance','tab'=>'receipts','entry'=>$candidate['id']]); ?>
  <section class="card">
   <a href="<?= e($receipt) ?>"><?= e(($candidate['display_number']?:'Beleg').' · '.dateDe($candidate['document_date'])) ?></a>
   <h3><?= e($candidate['counterparty']?:Finance::KINDS[$candidate['kind']]) ?></h3>
   <p><?= e($candidate['description']) ?></p>
   <p>Beleg <?= e(euro((int)$candidate['amount_cents'])) ?> · Offen <?= e(euro($rest)) ?></p>
   <?php if($posting['problems']): ?>
    <p class="notice"><?= e(implode(' · ',$posting['problems'])) ?></p>
    <?php if($previous): ?><p>Frühere Buchung mit diesem Geschäftspartner · <?= e($previous['label']) ?>. Vergleiche die Belege unten, bevor du den vorhandenen Beleg ergänzt.</p><?php endif ?>
    <a class="btn btn-outline theme-secondary" href="<?= e($receipt) ?>">Buchungsangaben prüfen</a>
   <?php else: ?>
    <details><summary>Buchung und Steuer anzeigen</summary>
     <p><?= e(implode(' / ',$posting['labels'])) ?></p>
     <p>Die Steuerangaben des Belegs bleiben erhalten. Zahlungsdatum <?= e(dateDe($t['booked_on'])) ?>.</p>
    </details>
    <form method="post" action="<?= e(url($quick)) ?>">
     <?= $sourceFields('quick-allocate').hidden('entry_id',$candidate['id']).hidden('entry_version',$candidate['version']) ?>
     <button class="btn btn-solid theme-primary" name="accept" value="1"><?= e(euro($rest)) ?> diesem Beleg zuordnen</button>
    </form>
   <?php endif ?>
  </section>
  <?php endforeach; ?>
 <?php elseif(!$offer): ?><p>Kein offener Einnahmen- oder Ausgabenbeleg mit genau diesem Restbetrag gefunden.</p><?php endif ?>
 <?php if($choices): $reviewList=false;require __DIR__.'/dues-payment-form.php';endif ?>
 <section class="card">
  <h2><?= $options||$offer?'Etwas anderes?':'Was möchtest du tun?' ?></h2>
  <?php $newEntry=array_replace($bankContext,['tab'=>'receipts','new_entry'=>1,'kind'=>$incoming?'income':'expense','source_transaction'=>$t['id']]);
  if($previous): ?>
   <h3>Wie bei früheren Belegen?</h3>
   <p><?= e($previous['label']) ?></p>
   <p>Zuletzt bei <?php foreach($previous['examples'] as $example): ?>
    <a href="<?= e(url(['view'=>'finance','tab'=>'receipts','entry'=>$example['id']])) ?>"><?= e(($example['number']?:'Beleg').' vom '.dateDe($example['day'])) ?></a>
   <?php endforeach ?></p>
   <p>Nur übernehmen, wenn Leistung und Steuer auf dem neuen Beleg übereinstimmen.</p>
   <?php if($options): ?><p>Wenn die Rechnung schon erfasst ist, nutze den vorhandenen Beleg oben.</p><?php else: ?>
   <a class="btn btn-outline theme-secondary" href="<?= e(url($newEntry+['use_posting'=>$previous['hash']])) ?>">Neuen Beleg mit Vorschlag öffnen</a>
   <?php endif ?>
  <?php endif ?>
  <?php if($catalog['total']): ?><a class="btn btn-outline theme-secondary" href="<?= e(url($full)) ?>#open-receipts">Belege suchen oder Teilbetrag zuordnen</a><?php endif ?>
  <a class="btn btn-outline theme-secondary" href="<?= e(url($newEntry)) ?>"><?= $incoming?'Einnahme':'Ausgabe' ?> mit Beleg erfassen</a>
  <a class="btn btn-outline theme-secondary" href="<?= e(url($full)) ?>#own-movement">Zwischen eigenen Konten umbuchen</a>
 </section>
 <?php endif;
 }catch(DomainException $ex){ ?><p class="error" role="alert"><?= e($ex->getMessage()) ?></p><?php } ?>
 <a href="<?= e(url($full)) ?>">Alle Möglichkeiten und bisherige Zuordnungen anzeigen</a>
</section>
