<?php declare(strict_types=1);
use Kulturhus\Verein\Finance;
$hint=$t['hints']??$finance->duesHints($t,$choices);
$hintYear=$hint['multiple']?'':(string)$hint['year'];
$duesStates=[];$periods=$finance->duesPeriods();
if($hintYear!==''){
    $stateCache[$hintYear]??=$finance->memberPaymentStates(array_column($choices,'id'),(int)$hintYear);
    $duesStates=$stateCache[$hintYear];
}
if(!isset($duesScriptLoaded)): $duesScriptLoaded=true; ?><script src="dues-payment.js?v=2" defer></script><?php endif;
$ordered=array_intersect_key(array_replace($hint['names'],$choices),$choices);
?>
<?php if($choices): ?>
<details class="card" <?=isset($duesPanel)?'id="bank-dues"':''?> <?= ($reviewList?empty($pastSelected):empty($alternativeDues)&&($hint['text']||($duesPanel??'')==='current'))?'open':'' ?>>
<summary><strong><?= !empty($alternativeDues)?'Andere Person, anderes Jahr oder Teilbetrag':'Mitgliedsbeitrag zuordnen' ?></strong></summary>
<form method="post" data-dues-payment="<?= (int)$t['remaining_cents'] ?>" data-hint-year="<?= e($hintYear) ?>" <?= $reviewList?'action="'.e(url(['view'=>'finance','tab'=>'bank','transaction'=>$t['id'],'dues_return'=>'1','dues_page'=>$review['page']]+array_diff_key($base,['dues_review'=>1]))).'"':'' ?>>
<?= csrf().hidden('action','assign-annual-payment').hidden('transaction_id',$t['id']).hidden('transaction_version',$t['version']).hidden('request_key',bin2hex(random_bytes(16))) ?>
<label>Wer zahlt? <select data-select-search class="form-control" name="payer_choice" required><option value="">Bitte auswählen</option>
<?php foreach($ordered as $choice=>$payer):
 $info=$duesStates[$payer['id']]??[];
 $existing=($info['state']??'unknown');
 $label=match($existing){'paid'=>!empty($info['historical'])?' · laut Verein bezahlt':' · bereits bezahlt','partial'=>' · noch '.euro($info['open_cents']).' offen',default=>''};
 if($label!=='')$label=' · '.$hintYear.$label.(!empty($info['voucher'])?' · '.$info['voucher']:''); ?>
<option value="<?= e($choice) ?>" <?= $reviewList&&!empty($t['certain'])&&empty($pastSelected)&&isset($hint['names'][$choice])?'selected':'' ?> data-periods="<?= e(json_encode($periods[$payer['id']]??[])) ?>" data-rate="<?= (int)$payer['amount_cents'] ?>" data-payer="<?= e($payer['name'].($payer['family_id']?' · Familie '.$payer['family_name']:'')) ?>" <?php if($label!==''): ?>data-status-label="<?= e($label) ?>"<?php endif ?> <?php if(in_array($existing,['paid','partial','open'],true)): ?>data-open="<?= $existing==='paid'?0:(int)$info['open_cents'] ?>"<?php endif ?>><?= e((isset($hint['names'][$choice])?'Vorschlag · ':'').$payer['name'].' · '.($payer['family_id']?'Familie '.$payer['family_name']:'Einzelbeitrag').' · '.euro((int)$payer['amount_cents']).$label) ?></option>
<?php endforeach ?></select></label>
<label>Beitragsjahr <input class="form-control" type="number" inputmode="numeric" min="2020" max="<?= (int)substr(Finance::today(),0,4)+1 ?>" name="dues_year" required value="<?= e($hint['multiple']?'':$hint['year']) ?>"></label>
<p><?= $hint['multiple']?'Mehrere Jahre im Verwendungszweck. Jedes Jahr einzeln zuordnen.':($hint['explicit']?'Jahr aus dem Verwendungszweck.':'Vorschlag nach Buchungsdatum. Bitte das Beitragsjahr prüfen.') ?></p>
<label>Davon für dieses Jahr in € <input class="form-control" name="dues_amount" inputmode="decimal" required value="<?= e(str_replace('.',',',Finance::decimal((int)$t['remaining_cents']))) ?>"></label>
<p role="status" data-dues-note></p>
<label><input type="checkbox" name="partial_dues" value="1"> Teilbetrag zuordnen und den Rest offen lassen</label>
<p>Eine Familienzahlung gilt für alle zugehörigen Mitglieder. Fehlende Jahresbelege werden intern angelegt. Kein Einzug und kein Versand.</p>
<label><input type="checkbox" name="confirm_dues" value="1" required> Person, Tarif, Jahr und Betrag für diesen Mitgliedsbeitrag ohne Gegenleistung stimmen.</label>
<button class="btn btn-solid theme-primary">Beitrag zuordnen</button>
</form></details>
<?php else: ?><p class="notice" role="status" <?=isset($duesPanel)?'id="bank-dues"':''?>>Für diesen Beitrag ist keine zahlende Person verfügbar. Prüfe die Mitgliederliste und vorhandene Jahresbelege.</p>
<?php endif;require __DIR__.'/past-dues.php'; ?>
