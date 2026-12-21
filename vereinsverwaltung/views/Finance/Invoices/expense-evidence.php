<?php declare(strict_types=1);
if($approval['original_count']||!$approval['documents_readable']||in_array($r['payment_state'],['cancelled','reversed'],true))return;
$evidenceStore=new \Kulturhus\Verein\DocumentRecords($db,(string)$_SESSION['actor']);
$evidenceInfo=$evidenceStore->expenseEvidence($r['id']);
$evidencePost=input($_POST,'action')==='record-payment'&&input($_POST,'id')===$r['id']?input($_POST,'evidence'):'';
$ownDefault=trim(preg_replace('/\s*\b(?:TAN|IBAN|BIC|MREF|EREF|CRED)\s*:.*$/isu','',$r['description']));
$formVersion=$evidencePost!==''?input($_POST,'version'):$r['version'];
$canFile=$documents->canSource('entry',$r['id'],true);
?>
<div class="card" id="expense-evidence">
<?php if($evidenceInfo['voucher']): ?>
<strong>Eigenbeleg vorhanden</strong>
<a class="btn btn-outline theme-secondary" href="<?= e(url(['document_file'=>$evidenceInfo['voucher'],'revision'=>1])) ?>">Eigenbeleg als PDF öffnen</a>
<?php else: ?>
<h3><?= $evidenceInfo['missing']?'Kein Originalbeleg vorhanden · vermerkt':'Welchen Beleg hast du?' ?></h3>
<?php if(!$evidenceInfo['missing']): ?><p><?= $r['payment_state']==='paid'?'Die Zahlung ist bereits erfasst. Du kannst jetzt den Beleg ergänzen.':'Wähle, wie du die Ausgabe belegen möchtest. Die Zahlung bleibt unverändert.' ?></p><?php endif ?>
<?php if($finance->canWrite()&&!$evidenceInfo['missing']): ?>
<details class="card" <?= $evidencePost==='missing'?'open':'' ?>><summary>Kein Beleg vorhanden</summary>
<form method="post"><?= csrf().hidden('action','record-payment').hidden('id',$r['id']).hidden('version',$formVersion).hidden('evidence','missing') ?>
<?php if($evidencePost==='missing'&&!empty($error)): ?><p class="error" role="alert">Vermerk nicht gespeichert. <?= e($error) ?></p><?php endif ?>
<label>Warum fehlt der Beleg? <input class="form-control" name="reason" required maxlength="300" value="<?= e($evidencePost==='missing'?input($_POST,'reason'):'') ?>"></label>
<p>Der Grund bleibt beim Vorgang. Es wird keine Zahlung gebucht.</p>
<button class="btn btn-outline theme-secondary">Fehlenden Beleg vermerken</button></form></details>
<?php endif ?>
<?php if($finance->canWrite()&&$canFile): ?>
<details class="card" <?= $evidencePost==='self-voucher'?'open':'' ?>><summary>Eigenbeleg erstellen</summary>
<?php if($r['payment_state']==='paid'&&$r['paid_on']): ?>
<p><?= e($r['display_number'].' · '.dateDe($r['paid_on']).' · '.euro((int)$r['amount_cents'])) ?></p>
<p>Wenn du keine Ersatzrechnung bekommst, dokumentiere den Ausnahmefall. Das PDF wird hier abgelegt. Bitte unterschreiben und den Zahlungsnachweis aufbewahren.</p>
<form method="post"><?= csrf().hidden('action','record-payment').hidden('id',$r['id']).hidden('version',$formVersion).hidden('evidence','self-voucher') ?>
<?php if($evidencePost==='self-voucher'&&!empty($error)): ?><p class="error" role="alert">Eigenbeleg nicht gespeichert. <?= e($error) ?></p><?php endif ?>
<?php foreach(['recipient'=>['An wen ging das Geld?',$r['counterparty'],160],'purpose'=>['Wofür war die Ausgabe?',$ownDefault,300],'reason'=>['Warum ist kein Original erhältlich?','',300],'issuer'=>['Dein Name als Aussteller','',120]] as $field=>[$label,$value,$max]): ?>
<label><?= e($label) ?><input class="form-control" name="<?= e($field) ?>" maxlength="<?= $max ?>" required value="<?= e($evidencePost==='self-voucher'?input($_POST,$field):$value) ?>"></label>
<?php endforeach ?>
<label><input name="confirmed" value="1" type="checkbox" required> Ich bestätige diese Angaben. Der Eigenbeleg weist keine Vorsteuer aus.</label>
<button class="btn btn-solid theme-primary">Eigenbeleg als PDF erstellen</button></form>
<?php else: ?><p>Für den Eigenbeleg fehlt das tatsächliche Zahlungsdatum. Ordne zuerst die nachgewiesene Zahlung zu.</p><?php endif ?>
</details><?php endif;endif ?>
<?php if($canFile): ?><a class="btn btn-outline theme-secondary" href="<?= e(url(['view'=>'documents','source_type'=>'entry','source_id'=>$r['id'],'new_document'=>1])) ?>">Originalbeleg hochladen</a><?php endif ?>
</div>
