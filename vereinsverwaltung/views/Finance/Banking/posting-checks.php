<?php declare(strict_types=1);if(!$postingChecks)return; ?>
<details class="card">
 <summary><strong><?= count($postingChecks) ?> <?= count($postingChecks)===1?'Beleg':'Belege' ?> mit offenen Buchungsangaben</strong></summary>
 <p>Die Zahlung ist bereits verknüpft. Prüfe für die EÜR den Bereich und das Buchungskonto am Beleg. Kein zweites Mal buchen.</p>
 <ul>
 <?php foreach($postingChecks as $check): ?>
  <li><a href="<?= e(url(['view'=>'finance','tab'=>'receipts','entry'=>$check['id']])) ?>"><?= e(dateDe($check['first_day']).' · '.($check['display_number']?:'Beleg').' · '.$check['description']) ?></a>
   <p><?= e(implode(' · ',array_filter([$check['missing_account']?'Buchungskonto fehlt':'',$check['review_sphere']?'Bereich fehlt oder ist ein Sammelposten':'']))) ?></p></li>
 <?php endforeach ?>
 </ul>
</details>
