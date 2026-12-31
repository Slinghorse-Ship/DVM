<?php declare(strict_types=1);
if(!$postingChecks)return;
$groupsByAccount=[];
foreach($postingChecks as $check){
    $category=\Kulturhus\Verein\Finance::CATEGORIES[$check['category']]??'Sonstige';
    $accountLabel=$check['codes']?'Konto '.$check['codes']:'Konto fehlt';
    $groupsByAccount[$category.' · '.$accountLabel][]=$check;
}
uasort($groupsByAccount,static fn($a,$b)=>count($b)<=>count($a));
?>
<details class="card">
 <summary><strong><?= count($postingChecks) ?> <?= count($postingChecks)===1?'Beleg':'Belege' ?> mit offenen Buchungsangaben</strong></summary>
 <p>Die Zahlung ist bereits verknüpft. Prüfe für die EÜR den Bereich und das Buchungskonto am Beleg. Kein zweites Mal buchen.</p>
 <p>Die Summen zeigen die vollständigen Belegwerte, auch bei Teilzahlungen.</p>
 <?php foreach($groupsByAccount as $groupTitle=>$groupRows): ?>
 <details>
  <summary><?= e($groupTitle) ?> · <?= count($groupRows) ?> <?= count($groupRows)===1?'Beleg':'Belege' ?> · <?= e(euro(array_sum(array_column($groupRows,'amount_cents')))) ?></summary>
  <ul>
  <?php foreach($groupRows as $check): ?>
   <li><a href="<?= e(url(['view'=>'finance','tab'=>'receipts','entry'=>$check['id']])) ?>"><?= e(($check['display_number']?:'Beleg').' · '.$check['description']) ?><br>
    <?= e($bankLedgerText('Belegdatum').' '.dateDe($check['document_date']).' · '.$bankLedgerText('Belegbetrag').' '.euro((int)$check['amount_cents'])) ?><br>
    <?= e($bankLedgerText('Erste Zahlung im Zeitraum').' '.dateDe($check['first_day'])) ?></a>
    <p><?= e(implode(' · ',array_filter([$check['missing_account']?'Buchungskonto fehlt':'',$check['review_sphere']?'Bereich prüfen':'']))) ?>
    <?php if($finance->canWrite()): ?><a href="<?= e(url(['view'=>'finance','tab'=>'receipts','entry'=>$check['id'],'edit_positions'=>1])) ?>">Buchungsangaben bearbeiten</a><?php endif ?></p></li>
  <?php endforeach ?>
  </ul>
 </details>
 <?php endforeach ?>
</details>
