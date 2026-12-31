<?php declare(strict_types=1);
$yearAccounts=array_column(array_filter($accountRows,static fn($a)=>$a['kind']==='offline'),null,'id');
$yearBase=['view'=>'finance','tab'=>'bank'];
$yearAccount=$accountId!==''?$accountId:array_key_first($yearAccounts);
?>
<div class="content bank-year-review">
 <a href="?view=finance&amp;tab=bank">← Bank &amp; Kasse</a>
 <h1>Jahresabgleich</h1>
 <p>Alle Bankbewegungen bis heute, einschließlich Bargeld und Umbuchungen. Die Salden ergeben sich aus dem erfassten Anfangsbestand und den gebuchten Umsätzen. Für die EÜR müssen offene Beträge einzeln geprüft werden.</p>
 <?php foreach($yearAccounts as $id=>$a): ?>
  <a class="btn <?= $yearAccount===$id?'btn-solid theme-primary':'btn-outline theme-secondary' ?>" href="<?= e(url($yearBase+['account'=>$id,'year_review'=>1])) ?>"><?= e($a['name']) ?></a>
 <?php endforeach; ?>
 <?php if(!isset($yearAccounts[$yearAccount])): ?><p>Bitte ein aktives Bankkonto wählen.</p>
 <?php else:
 $bankYears=$finance->bankYears($yearAccount);
 if(!$bankYears): ?><p>Keine gebuchten Umsätze vorhanden.</p><?php endif;
 foreach($bankYears as $yr=>$y):
  $scope=$yearBase+['account'=>$yearAccount,'bank_from'=>$y['from'],'bank_to'=>$y['to'],'bank_page'=>1];
  $pending=$scope+['assignment'=>'pending']; ?>
  <section class="card">
   <h2><?= (int)$yr ?> · <?= (int)$y['pending'] ?> von <?= (int)$y['n'] ?> offen</h2>
   <p><?= e(dateDe($y['from']).' bis '.dateDe($y['to'])) ?></p>
   <dl class="data-list">
    <?php foreach(['opening'=>'Buchsaldo zu Beginn','incoming'=>'Eingänge','outgoing'=>'Ausgänge','closing'=>'Buchsaldo am Ende'] as $k=>$label): ?>
     <dt><?= e($label) ?></dt><dd><?= e(euro((int)$y[$k])) ?></dd>
    <?php endforeach; ?>
   </dl>
   <?php foreach(['income'=>['pending_in','Eingänge'],'expense'=>['pending_out','Ausgänge']] as $direction=>[$k,$label]): if((int)$y[$k]>0): ?>
    <a class="btn btn-outline theme-secondary" href="<?= e(url($pending+['bank_direction'=>$direction])) ?>"><?= e($label.' prüfen · '.euro((int)$y[$k])) ?></a>
   <?php endif; endforeach; ?>
   <a class="btn btn-outline theme-secondary" href="<?= e(url($scope)) ?>">Alle Umsätze <?= (int)$yr ?></a>
   <?php $postingChecks=$finance->postingChecks($yearAccount,$y['from'],$y['to']);require __DIR__.'/posting-checks.php'; ?>
  </section>
 <?php endforeach; endif; ?>
</div>
