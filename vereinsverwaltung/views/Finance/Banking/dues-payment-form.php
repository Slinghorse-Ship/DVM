<?php declare(strict_types=1);
use Kulturhus\Verein\Finance;
$hint=$t['hints']??$finance->duesHints($t,$choices);
$ordered=array_intersect_key(array_replace($hint['names'],$choices),$choices);
?>
<details class="card" <?= !$reviewList&&$hint['text']?'open':'' ?>>
<summary><strong>Mitgliedsbeitrag zuordnen</strong></summary>
<form method="post" <?= $reviewList?'action="'.e(url(['view'=>'finance','tab'=>'bank','transaction'=>$t['id'],'dues_return'=>'1'])).'"':'' ?>>
<?= csrf().hidden('action','assign-annual-payment').hidden('transaction_id',$t['id']).hidden('transaction_version',$t['version']).hidden('request_key',bin2hex(random_bytes(16))) ?>
<label>Wer zahlt? <select class="form-control" name="payer_choice" required><option value="">Bitte auswählen</option>
<?php foreach($ordered as $choice=>$payer): ?>
<option value="<?= e($choice) ?>"><?= e((isset($hint['names'][$choice])?'Vorschlag · ':'').$payer['name'].' · '.($payer['family_id']?'Familie '.$payer['family_name']:'Einzelbeitrag').' · '.euro((int)$payer['amount_cents'])) ?></option>
<?php endforeach ?></select></label>
<label>Beitragsjahr <input class="form-control" type="number" min="2020" max="<?= (int)substr(Finance::today(),0,4)+1 ?>" name="dues_year" required value="<?= e($hint['multiple']?'':$hint['year']) ?>"></label>
<p><?= $hint['multiple']?'Mehrere Jahre im Verwendungszweck. Jedes Jahr einzeln zuordnen.':($hint['explicit']?'Jahr aus dem Verwendungszweck.':'Vorschlag nach Buchungsdatum. Bitte das Beitragsjahr prüfen.') ?></p>
<label>Davon für dieses Jahr in € <input class="form-control" name="dues_amount" inputmode="decimal" required value="<?= e(str_replace('.',',',Finance::decimal((int)$t['remaining_cents']))) ?>"></label>
<label><input type="checkbox" name="partial_dues" value="1"> Teilbetrag zuordnen und den Rest offen lassen</label>
<p>Eine Familienzahlung gilt für alle zugehörigen Mitglieder. Fehlende Jahresbelege werden intern angelegt. Kein Einzug und kein Versand.</p>
<label><input type="checkbox" name="confirm_dues" value="1" required> Person, Tarif, Jahr und Betrag für diesen Mitgliedsbeitrag ohne Gegenleistung stimmen.</label>
<button class="btn btn-solid theme-primary">Beitrag zuordnen</button>
</form></details>
