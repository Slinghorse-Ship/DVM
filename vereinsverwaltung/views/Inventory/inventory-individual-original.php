<?php declare(strict_types=1);
$indText=static fn(string$source,array$values=[]):string=>\Kulturhus\Native\Language\InventoryIndividualMessages::text($source,$managerLanguageMessages??[],$values);$indState=$inventoryIndividualState;$indRecovery=$indState['route'];
if($indState['key']!==null)$indRecovery['individual_request']=$indState['key'];$indRecovery['individual_recheck']=bin2hex(random_bytes(6));
?>
<link rel="stylesheet" href="inventory-individuals.css?v=1">
<?php if($indState['original']!==null&&($error!==''||$indState['blocked'])): ?>
<section class="card iv-individual-original" data-individual-original>
<?php if(isset($inventoryReviewIssue) && !$indState['blocked']): ?>
  <div id="inventory-individual-review" class="iv-individual-actions" role="group" aria-label="<?= e($indText('Angaben korrigieren')) ?>">
  <?php foreach($inventoryReviewIssue->values as $number): ?>
    <a class="btn btn-outline theme-secondary" href="#inventory-individual-row-<?= $number-1 ?>"><?= e($indText('Zu Einzelstück {number}',['number'=>(string)$number])) ?></a>
  <?php endforeach ?>
  </div>
<?php endif ?>
<details <?= $indState['blocked']?'open':'' ?>><summary><?= e($indText('Ursprüngliche Angaben anzeigen')) ?></summary>
<p><?= e($indText('Hier finden Sie Ihre Eingaben zum Vergleichen. Änderungen nehmen Sie im Formular vor.')) ?></p>
<pre><?= e(json_encode($indState['original'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR)) ?></pre>
<a class="btn btn-outline theme-secondary" href="<?= e(url($indRecovery)) ?>"><?= e($indText('Ursprüngliche Einzelstückanlage neu prüfen')) ?></a>
</details></section><?php endif ?>
<?php if($indState['saved']!==null): ?><section class="card iv-individual-original" data-individual-saved><h2><?= e($indText('Diese Einzelstückgruppe wurde bereits angelegt.')) ?></h2><p><?= e($indText('Die ursprüngliche Anlage wird nicht erneut ausgeführt. Die vorhandenen Einzelstücke öffnen oder ausdrücklich einen neuen Vorgang beginnen.')) ?></p><a class="btn btn-solid theme-primary" href="<?= e(url(['view'=>'inventory','tab'=>'items','group'=>$indState['saved']['group']])) ?>"><?= e($indText('Vorhandene Einzelstücke öffnen')) ?></a><a class="btn btn-outline theme-secondary" href="<?= e(url(['view'=>'inventory','tab'=>'items','new_item'=>'1','create_mode'=>'individual']+(($indState['context']['source']??'')!==''?['source'=>$indState['context']['source']]:[]))) ?>"><?= e($indText('Neuen Einzelstückvorgang beginnen')) ?></a></section><?php endif ?>
